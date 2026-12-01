<?php

namespace McsPluginy\shadowserver_api;

use App\Libraries\BladUi;
use App\Libraries\IncydentZapis;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\ZapisBatch;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Przebieg pluginu shadowserver_api: raz na 12 h raport „scan” z Shadowserver API v2
 * dla własnego ASN (query asn:ASN). Wymaga klucza API — bez klucza status pominieto.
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
     * Upsert wierszy raportu + incydenty dla nowych (dedup ip|port|tag|timestamp).
     *
     * @param list<array<string, mixed>> $wiersze
     */
    private function zapiszWiersze(int $teraz, array $wiersze): int
    {
        $daneIncydenty = [];
        $nowe = 0;
        foreach ($wiersze as $w) {
            $ip   = trim((string) ($w['ip'] ?? ''));
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $port = isset($w['port']) ? (int) $w['port'] : null;
            $tag  = is_array($w['tag'] ?? null) ? implode(',', $w['tag']) : (string) ($w['tag'] ?? '');
            $ts   = (string) ($w['timestamp'] ?? '');
            $proto = isset($w['protocol']) ? (string) $w['protocol'] : null;
            $typ  = (string) ($w['type'] ?? 'event');

            $istnieje = $this->db->table('mcs_shadowserver_api_wiersze')
                ->where('ip', $ip)->where('port', $port)->where('tag', $tag)->where('timestamp', $ts)
                ->get()->getRowArray();
            if ($istnieje !== null) {
                continue;
            }
            $nowe++;
            $this->db->table('mcs_shadowserver_api_wiersze')->insert([
                'ip' => $ip, 'port' => $port, 'protocol' => $proto, 'tag' => $tag,
                'timestamp' => $ts, 'pierwszy_raz' => self::fmt($teraz),
                'payload_json' => json_encode($w, JSON_UNESCAPED_UNICODE),
            ]);
            $daneIncydenty[] = [
                'zrodlo'           => self::ZRODLO,
                'klucz_dedupu'     => self::ZRODLO . '|' . $ip . '|' . ($port ?? '-') . '|' . $tag . '|' . $ts,
                'podmiot_typ'      => 'ip',
                'podmiot'          => $ip,
                'zaobserwowano_at' => self::fmt($teraz),
                'waga'             => 'medium',
                'wersja_wagi'      => 'v1',
                'kategoria'        => 'shadowserver',
                'tytul'            => mb_substr('Shadowserver ' . $typ . ': ' . $ip . ($port !== null ? ':' . $port : '') . ($tag !== '' ? ' [' . $tag . ']' : ''), 0, 255),
                'payload'          => $w,
            ];
        }

        if ($daneIncydenty === []) {
            return 0;
        }

        $wyniki = $this->zapis->zapiszWiele($daneIncydenty);

        $mapa = [];
        $i    = 0;
        foreach ($wiersze as $w) {
            $ip = trim((string) ($w['ip'] ?? ''));
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $port = isset($w['port']) ? (int) $w['port'] : null;
            $tagW = is_array($w['tag'] ?? null) ? implode(',', $w['tag']) : (string) ($w['tag'] ?? '');
            $wiersz = $this->db->table('mcs_shadowserver_api_wiersze')
                ->where('ip', $ip)->where('port', $port)->where('tag', $tagW)->where('timestamp', (string) ($w['timestamp'] ?? ''))
                ->get()->getRowArray();
            if (is_array($wiersz) && (int) ($wiersz['incydent_id'] ?? 0) === 0) {
                $mapa[(int) $wiersz['id']] = $wyniki[$i]['incydent_id'];
            }
            $i++;
        }
        foreach (array_chunk($mapa, 500, true) as $paczka) {
            ZapisBatch::updateCaseWhereIn($this->db, 'mcs_shadowserver_api_wiersze', 'incydent_id', 'id', $paczka);
        }

        return count($wyniki);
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
