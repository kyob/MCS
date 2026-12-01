<?php

namespace McsPluginy\shadowserver_api;

use App\Libraries\BladUi;
use App\Libraries\IncydentZapis;
use App\Libraries\Siec\AsMatcher;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Przebieg pluginu shadowserver_api: raz na 12 h reports/query z Shadowserver API v2
 * dla własnego ASN (ostatnie 7 dni). Wymaga klucza API — bez klucza status pominieto.
 * Nowe wiersze → incydenty (zrodlo=shadowserver_api).
 */
class Serwis
{
    public const ZRODLO = 'shadowserver_api';

    private const MIN_ODSTEP_S = 43200; // 12 h
    private const MAX_BACKOFF_S = 86400;
    private const PROGRAM = 'reports/query';

    /** Zakres dat raportów (dni wstecz) i limit wierszy na przebieg. */
    private const DNI_WSTECZ = 7;

    private const LIMIT_WIERSZY = 1000;

    private BaseConnection $db;
    private Klient $klient;
    private IncydentZapis $zapis;

    /** @var callable(): int */
    private $zegar;

    /** @var callable(): int */
    private $asn;

    /**
     * @param (callable(): int)|null $asn
     */
    public function __construct(
        ?BaseConnection $db = null,
        ?Klient $klient = null,
        ?IncydentZapis $zapis = null,
        ?callable $zegar = null,
        ?callable $asn = null,
    ) {
        $this->db     = $db ?? Database::connect();
        $this->klient = $klient ?? Klient::fromOpcje();
        $this->zapis  = $zapis ?? new IncydentZapis($this->db);
        $this->zegar  = $zegar ?? static fn (): int => time();
        $this->asn    = $asn ?? static fn (): int => AsMatcher::asn();
    }

    /**
     * @return array{status: string, msg: string, wiersze?: int, incydenty?: int}
     */
    public function uruchom(): array
    {
        if (! $this->klient->maKlucz()) {
            return ['status' => 'pominieto', 'msg' => 'pominięto — brak klucza Shadowserver API (Wtyczki → Shadowserver API → Klucz: apiKey + apiSecret)'];
        }

        $teraz = ($this->zegar)();
        $stan  = $this->stan();

        $nastepne = self::ts($stan['nastepne_po'] ?? null);
        $proba    = self::ts($stan['ostatnia_proba_at'] ?? null);
        if ($proba !== null && $teraz - $proba < self::MIN_ODSTEP_S) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, raz na 12 h)'];
        }
        if ($nastepne !== null && $teraz < $nastepne) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (backoff po błędzie)'];
        }

        $this->zapiszStan(['ostatnia_proba_at' => self::fmt($teraz)]);

        try {
            $asn = ($this->asn)();
            $ping = $this->klient->ping();
            if (! $ping['ok']) {
                throw new \RuntimeException('API test/ping: ' . $ping['blad']);
            }

            $zakres = gmdate('Y-m-d', $teraz - self::DNI_WSTECZ * 86400) . ':' . gmdate('Y-m-d', $teraz);
            $raport = $this->klient->raportyAsn($asn, $zakres, self::LIMIT_WIERSZY);
            if (! $raport['ok']) {
                throw new \RuntimeException('API ' . self::PROGRAM . ': ' . $raport['blad']);
            }

            $incydenty = $this->zapiszWiersze($teraz, $raport['dane']);
            $ile = count($raport['dane']);

            $msg = sprintf('Shadowserver API %s: AS%d, zakres=%s, wiersze=%d, incydenty=%d', self::PROGRAM, $asn, $zakres, $ile, $incydenty);

            $this->zapiszStan([
                'ostatnie_ok_at' => self::fmt($teraz),
                'nastepne_po'    => self::fmt($teraz + self::MIN_ODSTEP_S),
                'bledy_z_rzedu'  => 0,
                'wynik'          => $incydenty > 0 ? 'trafienie' : 'czysto',
                'wynik_at'       => self::fmt($teraz),
                'wiersze'        => $ile,
                'incydenty'      => $incydenty,
            ]);
            $this->historia($teraz, 'ok', $ile, $incydenty, null);

            return ['status' => 'ok', 'msg' => $msg, 'wiersze' => $ile, 'incydenty' => $incydenty];
        } catch (\Throwable $e) {
            $bladUi = BladUi::komunikat($e, 'shadowserver_api pobieranie');
            $bledy  = (int) ($stan['bledy_z_rzedu'] ?? 0) + 1;
            $po     = $teraz + min(self::MAX_BACKOFF_S, self::MIN_ODSTEP_S * (2 ** min(10, $bledy - 1)));
            $this->zapiszStan([
                'bledy_z_rzedu'   => $bledy,
                'ostatni_blad'    => mb_substr($bladUi, 0, 1000),
                'ostatni_blad_at' => self::fmt($teraz),
                'nastepne_po'     => self::fmt($po),
            ]);
            $this->historia($teraz, 'blad', null, null, $bladUi);

            return ['status' => 'blad', 'msg' => $bladUi . ' — wynik bez zmian, ponowna próba po ' . gmdate('Y-m-d H:i', $po) . ' UTC'];
        }
    }

    /**
     * Zapis nowych wierszy raportu + incydenty (dedup ip|port|tag|timestamp).
     * Dedup w pamięci i jednym SELECT-em; incydenty i wiersze w jednej transakcji,
     * wiersz dostaje incydent_id po kluczu dedupu (nie po pozycji).
     *
     * @param list<array<string, mixed>> $wiersze
     */
    private function zapiszWiersze(int $teraz, array $wiersze): int
    {
        /** @var array<string, array{wiersz: array<string, mixed>, incydent: array<string, mixed>}> $nowe */
        $nowe = [];
        foreach ($wiersze as $w) {
            $ip = trim((string) ($w['ip'] ?? ''));
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $port  = isset($w['port']) && $w['port'] !== '' ? (int) $w['port'] : null;
            $tag   = mb_substr(is_array($w['tag'] ?? null) ? implode(',', $w['tag']) : (string) ($w['tag'] ?? ''), 0, 64);
            $ts    = mb_substr((string) ($w['timestamp'] ?? ''), 0, 32);
            $proto = isset($w['protocol']) ? mb_substr((string) $w['protocol'], 0, 8) : null;
            $typ   = (string) ($w['type'] ?? 'event');
            $klucz = self::kluczDedupu($ip, $port, $tag, $ts);
            if (isset($nowe[$klucz])) {
                continue; // duplikat w tej samej odpowiedzi API
            }
            $nowe[$klucz] = [
                'wiersz' => [
                    'ip' => $ip, 'port' => $port, 'protocol' => $proto, 'tag' => $tag,
                    'timestamp' => $ts, 'pierwszy_raz' => self::fmt($teraz),
                    'payload_json' => json_encode($w, JSON_UNESCAPED_UNICODE),
                ],
                'incydent' => [
                    'zrodlo'           => self::ZRODLO,
                    'klucz_dedupu'     => $klucz,
                    'podmiot_typ'      => 'ip',
                    'podmiot'          => $ip,
                    'zaobserwowano_at' => self::fmt($teraz),
                    'waga'             => 'medium',
                    'wersja_wagi'      => 'v1',
                    'kategoria'        => 'shadowserver',
                    'tytul'            => mb_substr('Shadowserver ' . $typ . ': ' . $ip . ($port !== null ? ':' . $port : '') . ($tag !== '' ? ' [' . $tag . ']' : ''), 0, 255),
                    'payload'          => $w,
                ],
            ];
        }
        if ($nowe === []) {
            return 0;
        }

        // Odrzuć wiersze już zapisane we wcześniejszych przebiegach (jeden SELECT na paczkę IP).
        $ipki = array_values(array_unique(array_map(static fn (array $n): string => $n['wiersz']['ip'], $nowe)));
        foreach (array_chunk($ipki, 500) as $paczka) {
            $istniejace = $this->db->table('mcs_shadowserver_api_wiersze')
                ->select('ip, port, tag, timestamp')
                ->whereIn('ip', $paczka)
                ->get()->getResultArray();
            foreach ($istniejace as $r) {
                unset($nowe[self::kluczDedupu(
                    (string) $r['ip'],
                    $r['port'] !== null ? (int) $r['port'] : null,
                    (string) $r['tag'],
                    (string) $r['timestamp'],
                )]);
            }
        }
        if ($nowe === []) {
            return 0;
        }

        $this->db->transException(true)->transStart();
        $wyniki = $this->zapis->zapiszWiele(array_values(array_column($nowe, 'incydent')));
        $doWstawienia = [];
        $i = 0;
        foreach ($nowe as $n) {
            $doWstawienia[] = $n['wiersz'] + ['incydent_id' => $wyniki[$i]['incydent_id'] ?? null];
            $i++;
        }
        foreach (array_chunk($doWstawienia, 500) as $paczka) {
            $this->db->table('mcs_shadowserver_api_wiersze')->insertBatch($paczka);
        }
        $this->db->transComplete();

        return count($nowe);
    }

    public static function kluczDedupu(string $ip, ?int $port, string $tag, string $ts): string
    {
        return self::ZRODLO . '|' . $ip . '|' . ($port ?? '-') . '|' . $tag . '|' . $ts;
    }

    /** @return array<string, mixed> */
    public function stan(): array
    {
        $w = $this->db->table('mcs_shadowserver_api_stan')->where('id', 1)->get()->getRowArray();

        return is_array($w) ? $w : [];
    }

    /** @param array<string, mixed> $dane */
    private function zapiszStan(array $dane): void
    {
        $this->db->table('mcs_shadowserver_api_stan')->where('id', 1)->update($dane);
    }

    private function historia(int $teraz, string $status, ?int $wiersze, ?int $incydenty, ?string $blad): void
    {
        $this->db->table('mcs_shadowserver_api_historia')->insert([
            'started_at' => self::fmt($teraz),
            'zakonczono' => self::fmt($teraz),
            'status'     => $status,
            'wiersze'    => $wiersze ?? 0,
            'incydenty'  => $incydenty ?? 0,
            'blad'       => $blad !== null ? mb_substr($blad, 0, 2000) : null,
        ]);
    }

    public static function fmt(int $ts): string
    {
        return gmdate('Y-m-d H:i:sP', $ts);
    }

    public static function ts(mixed $v): ?int
    {
        if (is_string($v) && $v !== '') {
            $t = strtotime($v);

            return $t === false ? null : $t;
        }

        return null;
    }
}
