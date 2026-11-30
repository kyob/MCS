<?php

namespace McsPluginy\kev_epss;

use App\Libraries\ImportHarmonogram;
use App\Libraries\StanGodzinny;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Przebieg kev_epss: harmonogram (raz na dobę) → KEV JSON + EPSS CSV → upsert mcs_kev_epss.
 */
final class Serwis
{
    public const ZRODLO = 'kev_epss';

    private const MIN_ODSTEP_S = 86400; // raz na dobę

    private Klient $klient;

    private Parser $parser;

    private StanGodzinny $stan;

    private BaseConnection $db;

    private int $teraz;

    public function __construct(
        ?Klient $klient = null,
        ?Parser $parser = null,
        ?StanGodzinny $stan = null,
        ?BaseConnection $db = null,
        ?int $teraz = null,
    ) {
        $this->klient = $klient ?? Klient::fromOpcje();
        $this->parser = $parser ?? new Parser();
        $this->stan   = $stan ?? new StanGodzinny();
        $this->db     = $db ?? \Config\Database::connect();
        $this->teraz  = $teraz ?? time();
    }

    /**
     * @return array{status: string, msg: string, kev: int, epss: int}
     */
    public function uruchom(): array
    {
        $zapisany = $this->stan->odczyt(self::ZRODLO);
        if ($zapisany['ostatnia_proba_at'] !== null
            && $this->teraz - $zapisany['ostatnia_proba_at'] < self::MIN_ODSTEP_S
        ) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, raz na dobę)', 'kev' => 0, 'epss' => 0];
        }
        if ($zapisany['nastepne_po'] !== null && $this->teraz < $zapisany['nastepne_po']) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (backoff po błędzie)', 'kev' => 0, 'epss' => 0];
        }

        $this->stan->zapisz(self::ZRODLO, $this->teraz, $this->teraz + self::MIN_ODSTEP_S, 0);

        try {
            $kev = $this->klient->pobierzKev();
            if (! $kev['ok']) {
                return $this->blad('KEV: ' . $kev['blad'], $zapisany['bledy_z_rzedu']);
            }
            $epss = $this->klient->pobierzEpss();
            if (! $epss['ok']) {
                return $this->blad('EPSS: ' . $epss['blad'], $zapisany['bledy_z_rzedu']);
            }

            $kevParsed = $this->parser->kev($kev['body']);
            if (! $kevParsed['ok']) {
                return $this->blad('KEV parse: ' . $kevParsed['blad'], $zapisany['bledy_z_rzedu']);
            }
            $epssParsed = $this->parser->epss($epss['body']);
            if (! $epssParsed['ok']) {
                return $this->blad('EPSS parse: ' . $epssParsed['blad'], $zapisany['bledy_z_rzedu']);
            }

            $nKev  = count($kevParsed['rekordy']);
            $nEpss = count($epssParsed['rekordy']);
            $this->zapiszDoBazy($kevParsed['rekordy'], $epssParsed['rekordy']);
            $this->log('pobrano', "KEV: {$nKev} CVE, EPSS: {$nEpss} CVE");
            $this->stan->zapisz(self::ZRODLO, $this->teraz, $this->teraz + self::MIN_ODSTEP_S, 0);

            return [
                'status' => 'ok',
                'msg'    => "KEV: {$nKev} CVE, EPSS: {$nEpss} CVE",
                'kev'    => $nKev,
                'epss'   => $nEpss,
            ];
        } catch (Throwable $e) {
            return $this->blad('wyjątek: ' . $e->getMessage(), $zapisany['bledy_z_rzedu']);
        }
    }

    /**
     * @param list<array{cve: string, date_released: ?string, due_date: ?string, vulnerability: string, action: string, ransomware: string}> $kevRekordy
     * @param array<string, array{score: ?float, percentile: ?float}> $epssRekordy
     */
    private function zapiszDoBazy(array $kevRekordy, array $epssRekordy): void
    {
        $teraz = gmdate('Y-m-d H:i:sP', $this->teraz);
        $kevByCve = [];
        foreach ($kevRekordy as $r) {
            $kevByCve[$r['cve']] = $r;
        }

        $wszystkieCve = array_unique(array_merge(array_keys($epssRekordy), array_keys($kevByCve)));
        sort($wszystkieCve);

        $this->db->transStart();
        foreach (array_chunk($wszystkieCve, 500) as $chunk) {
            $wiersze = [];
            foreach ($chunk as $cve) {
                $kev  = $kevByCve[$cve] ?? null;
                $epss = $epssRekordy[$cve] ?? null;
                $wiersze[] = [
                    'cve'               => $cve,
                    'kev'               => $kev !== null,
                    'kev_date_released' => $kev['date_released'] ?? null,
                    'kev_due_date'      => $kev['due_date'] ?? null,
                    'kev_vulnerability' => $kev['vulnerability'] ?? null,
                    'kev_action'        => $kev['action'] ?? null,
                    'kev_ransomware'    => $kev['ransomware'] ?? 'Unknown',
                    'epss_score'        => $epss['score'] ?? null,
                    'epss_percentile'   => $epss['percentile'] ?? null,
                    'ostatni_import_at' => $teraz,
                ];
            }
            \App\Libraries\ZapisBatch::upsert(
                $this->db,
                'mcs_kev_epss',
                $wiersze,
                '(cve)',
                ['kev = EXCLUDED.kev', 'kev_date_released = EXCLUDED.kev_date_released', 'kev_due_date = EXCLUDED.kev_due_date', 'kev_vulnerability = EXCLUDED.kev_vulnerability', 'kev_action = EXCLUDED.kev_action', 'kev_ransomware = EXCLUDED.kev_ransomware', 'epss_score = EXCLUDED.epss_score', 'epss_percentile = EXCLUDED.epss_percentile', 'ostatni_import_at = EXCLUDED.ostatni_import_at'],
            );
        }
        // CVE które zniknęły z KEV — oznacz jako nie-KEV (chunky, bez whereNotIn na dużej liście).
        $kevCve = array_keys($kevByCve);
        foreach (array_chunk($kevCve, 500) as $chunk) {
            $this->db->table('mcs_kev_epss')
                ->where('kev', true)
                ->whereNotIn('cve', $chunk)
                ->set('kev', false)
                ->update();
        }
        if ($kevCve === []) {
            $this->db->table('mcs_kev_epss')->where('kev', true)->set('kev', false)->update();
        }
        $this->db->transComplete();

        $this->db->table('mcs_kev_epss_stan')->where('id', 1)->update([
            'wynik'        => 'ok',
            'wynik_at'     => $teraz,
            'rekordy_kev'  => count($kevByCve),
            'rekordy_epss' => count($epssRekordy),
            'ostatnie_ok_at' => $teraz,
        ]);
    }

    /**
     * @return array{status: string, msg: string, kev: int, epss: int}
     */
    private function blad(string $msg, int $bledyZRzedu): array
    {
        $n = $bledyZRzedu + 1;
        $this->stan->zapisz(self::ZRODLO, $this->teraz, ImportHarmonogram::poBledzie($this->teraz, $n), $n);
        $this->log('blad', $msg);
        $this->db->table('mcs_kev_epss_stan')->where('id', 1)->update([
            'wynik'           => 'blad',
            'wynik_at'        => gmdate('Y-m-d H:i:sP', $this->teraz),
            'ostatni_blad'    => mb_substr($msg, 0, 500),
            'ostatni_blad_at' => gmdate('Y-m-d H:i:sP', $this->teraz),
            'bledy_z_rzedu'   => $n,
        ]);

        return ['status' => 'blad', 'msg' => $msg, 'kev' => 0, 'epss' => 0];
    }

    private function log(string $zdarzenie, string $opis): void
    {
        $this->db->table('mcs_kev_epss_historia')->insert([
            'at'        => gmdate('Y-m-d H:i:sP', $this->teraz),
            'zdarzenie' => $zdarzenie,
            'opis'      => mb_substr($opis, 0, 2000),
        ]);
    }
}
