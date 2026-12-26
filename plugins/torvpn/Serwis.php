<?php

namespace McsPluginy\torvpn;

use App\Libraries\BladUi;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Przebieg pluginu torvpn: raz na 12 h pobiera listy Tor exit / FireHOL L1 / AWS / GCP
 * i podmienia wpisy w mcs_torvpn_wpisy (stare wpisy źródła usuwane po udanym imporcie).
 * Bez incydentów — dane służą enrichmentowi per IP na /ip/{ip}.
 */
class Serwis
{
    public const ZRODLO = 'torvpn';

    private const MIN_ODSTEP_S = 3600;
    private const INTERWAL_S  = 12 * 3600;
    private const MAX_BACKOFF_S = 86400;
    private const PACZKA = 500;

    private BaseConnection $db;
    private Klient $klient;
    private Parser $parser;

    /** @var callable(): int */
    private $zegar;

    public function __construct(
        ?BaseConnection $db = null,
        ?Klient $klient = null,
        ?callable $zegar = null,
    ) {
        $this->db     = $db ?? Database::connect();
        $this->klient = $klient ?? Klient::fromOpcje();
        $this->parser = new Parser();
        $this->zegar  = $zegar ?? static fn (): int => time();
    }

    /**
     * @return array{status: string, msg: string, zrodla?: int, wpisy?: int}
     */
    public function uruchom(): array
    {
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
            $start   = self::fmt($teraz);
            $wpisy   = 0;
            $zrodlaOk = 0;
            foreach (array_keys(Klient::ZRODLA) as $z) {
                $r = $this->klient->pobierz($z);
                if (! $r['ok']) {
                    throw new \RuntimeException($z . ': ' . ($r['blad'] !== '' ? $r['blad'] : 'HTTP ' . $r['http_code']));
                }
                $wpisyZ = $this->parser->parsuj($z, $r['body']);
                $kat    = Klient::kategoria($z);
                $batch  = [];
                foreach ($wpisyZ as $w) {
                    $batch[] = [
                        'zrodlo'    => $z,
                        'kategoria' => $kat,
                        'ip'        => $w['ip'],
                        'cidr'      => $w['cidr'],
                        'nazwa'     => $w['nazwa'],
                        'import_at' => $start,
                    ];
                }
                $this->podmienWpisy($z, $batch, $start);
                $wpisy   += count($batch);
                $zrodlaOk++;
            }

            $msg = sprintf('torvpn OK: źródła=%d, wpisy=%d (raz na 12 h)', $zrodlaOk, $wpisy);
            $this->zapiszStan([
                'ostatnie_ok_at' => $start,
                'nastepne_po'    => self::fmt($teraz + self::INTERWAL_S),
                'bledy_z_rzedu'  => 0,
                'wynik'          => 'ok',
                'wynik_at'       => $start,
                'wpisy'          => $wpisy,
            ]);
            $this->historia($teraz, 'ok', $zrodlaOk, $wpisy, null);

            return ['status' => 'ok', 'msg' => $msg, 'zrodla' => $zrodlaOk, 'wpisy' => $wpisy];
        } catch (\Throwable $e) {
            $bladUi = BladUi::komunikat($e, 'torvpn pobieranie');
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
     * Zapis paczkami (compileBinds w CI4 rośnie kwadratowo z liczbą parametrów).
     * Transakcja: błąd w dowolnej paczce nie zostawia połowy importu.
     *
     * @param list<array<string, mixed>> $wiersze
     */
    private function podmienWpisy(string $zrodlo, array $wiersze, string $start): void
    {
        $this->db->transException(true)->transStart();

        try {
            foreach (array_chunk($wiersze, self::PACZKA) as $paczka) {
                \App\Libraries\ZapisBatch::upsert(
                    $this->db,
                    'mcs_torvpn_wpisy',
                    $paczka,
                    '(zrodlo, cidr, ip)',
                    ['kategoria = EXCLUDED.kategoria', 'nazwa = EXCLUDED.nazwa', 'import_at = EXCLUDED.import_at'],
                );
            }
            // stare wpisy tego źródła sprzed bieżącego importu — usuwamy po zapisie całości
            $this->db->table('mcs_torvpn_wpisy')->where('zrodlo', $zrodlo)->where('import_at <', $start)->delete();

            if ($this->db->transComplete() === false) {
                throw new \RuntimeException('torvpn: transakcja zapisu wpisów nieudana');
            }
        } catch (\Throwable $e) {
            $this->db->transRollback();
            // inaczej tryb strict cofałby kolejne transakcje w tym procesie (mcs:pobierz all)
            $this->db->resetTransStatus();

            throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function stan(): array
    {
        $w = $this->db->table('mcs_torvpn_stan')->where('id', 1)->get()->getRowArray();

        return is_array($w) ? $w : [];
    }

    /** @param array<string, mixed> $dane */
    private function zapiszStan(array $dane): void
    {
        $this->db->table('mcs_torvpn_stan')->where('id', 1)->update($dane);
    }

    private function historia(int $teraz, string $status, ?int $zrodla, ?int $wpisy, ?string $blad): void
    {
        $this->db->table('mcs_torvpn_historia')->insert([
            'started_at' => self::fmt($teraz),
            'zakonczono' => self::fmt($teraz),
            'status'     => $status,
            'zrodla'     => $zrodla ?? 0,
            'wpisy'      => $wpisy ?? 0,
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
