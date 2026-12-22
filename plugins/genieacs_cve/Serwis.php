<?php

namespace McsPluginy\genieacs_cve;

use App\Libraries\ImportHarmonogram;
use App\Libraries\IncydentZapis;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\StanGodzinny;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Przebieg genieacs_cve: GenieACS NBI → inwentarz CPE → dopasowanie do mcs_kev_epss →
 * trafienia per urządzenie + incydenty per IP klienta (tylko gdy external_ip w naszym AS).
 */
final class Serwis
{
    public const ZRODLO = 'genieacs_cve';

    private const MIN_ODSTEP_S = 21600; // raz na 6 h

    private Klient $klient;

    private Parser $parser;

    private StanGodzinny $stan;

    private AsMatcher $matcher;

    private IncydentZapis $zapis;

    private ?\App\Libraries\Enrichment\LmsMapowanieDbClient $lmsDb;

    private BaseConnection $db;

    private int $teraz;

    public function __construct(
        ?Klient $klient = null,
        ?Parser $parser = null,
        ?StanGodzinny $stan = null,
        ?AsMatcher $matcher = null,
        ?IncydentZapis $zapis = null,
        ?BaseConnection $db = null,
        ?int $teraz = null,
        ?\App\Libraries\Enrichment\LmsMapowanieDbClient $lmsDb = null,
    ) {
        $this->klient  = $klient ?? Klient::fromOpcje();
        $this->parser  = $parser ?? new Parser();
        $this->stan    = $stan ?? new StanGodzinny();
        $this->matcher = $matcher ?? new AsMatcher();
        $this->zapis   = $zapis ?? new IncydentZapis();
        $this->lmsDb   = $lmsDb;
        $this->db      = $db ?? \Config\Database::connect();
        $this->teraz   = $teraz ?? time();
    }

    /**
     * @return array{status: string, msg: string, urzadzenia: int, trafienia: int}
     */
    public function uruchom(): array
    {
        if (! $this->klient->czySkonfigurowany()) {
            return ['status' => 'blad', 'msg' => 'brak konfiguracji mcs.genieacs.nbi/username/password', 'urzadzenia' => 0, 'trafienia' => 0];
        }

        $zapisany = $this->stan->odczyt(self::ZRODLO);
        if ($zapisany['ostatnia_proba_at'] !== null
            && $this->teraz - $zapisany['ostatnia_proba_at'] < self::MIN_ODSTEP_S
        ) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, raz na 6 h)', 'urzadzenia' => 0, 'trafienia' => 0];
        }
        if ($zapisany['nastepne_po'] !== null && $this->teraz < $zapisany['nastepne_po']) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (backoff po błędzie)', 'urzadzenia' => 0, 'trafienia' => 0];
        }

        $this->stan->zapisz(self::ZRODLO, $this->teraz, $this->teraz + self::MIN_ODSTEP_S, 0);

        try {
            $pobrane = $this->klient->pobierzUrzadzenia();
            if (! $pobrane['ok']) {
                return $this->blad($pobrane['blad'], $zapisany['bledy_z_rzedu']);
            }

            $minEpss = (float) \App\Libraries\OpcjeMcs::tekst('mcs.genieacs.minEpss');
            $kevOnly = \App\Libraries\OpcjeMcs::jestTak('mcs.genieacs.kevOnly');

            $kevEpss = $this->pobierzKevEpss($minEpss, $kevOnly);
            if ($kevEpss === []) {
                return $this->blad('brak danych KEV/EPSS — najpierw uruchom wtyczkę kev_epss', $zapisany['bledy_z_rzedu']);
            }

            $teraz = gmdate('Y-m-d H:i:sP', $this->teraz);
            $liczbaUrzadzen = 0;
            $liczbaTrafien  = 0;
            $incydenty      = [];

            foreach ($pobrane['urzadzenia'] as $dev) {
                $cpe = $this->parser->urzadzenie($dev);
                if ($cpe === null) {
                    continue;
                }
                $liczbaUrzadzen++;
                // CPE bez external_ip: rozwiąż klienta przez WAN MAC w LMS (macs JOIN nodes).
                $resolvedIp = null;
                if ($cpe['external_ip'] === null && ! empty($cpe['wan_mac'])) {
                    $resolvedIp = $this->lmsLookupIpByMac($cpe['wan_mac']);
                }
                \App\Libraries\ZapisBatch::upsert(
                    $this->db,
                    'mcs_genieacs_cve_urzadzenia',
                    [[
                        'device_id'       => $cpe['device_id'],
                        'oui'             => $cpe['oui'],
                        'producent'       => $cpe['producent'],
                        'model'           => $cpe['model'],
                        'firmware'        => $cpe['firmware'],
                        'external_ip'     => $cpe['external_ip'],
                        'wan_mac'         => $cpe['wan_mac'] ?? null,
                        'resolved_ip'     => $resolvedIp,
                        'serial'          => $cpe['serial'],
                        'ostatni_seen_at' => $teraz,
                    ]],
                    '(device_id)',
                    ['oui = EXCLUDED.oui', 'producent = EXCLUDED.producent', 'model = EXCLUDED.model', 'firmware = EXCLUDED.firmware', 'external_ip = EXCLUDED.external_ip', 'wan_mac = EXCLUDED.wan_mac', 'resolved_ip = EXCLUDED.resolved_ip', 'serial = EXCLUDED.serial', 'ostatni_seen_at = EXCLUDED.ostatni_seen_at'],
                );
                if ($cpe['external_ip'] === null && $resolvedIp !== null) {
                    $cpe['external_ip'] = $resolvedIp;
                }

                $cve = $this->parser->dopasujCve($cpe, $kevEpss, $minEpss, $kevOnly);
                foreach ($cve as $c) {
                    $liczbaTrafien++;
                    \App\Libraries\ZapisBatch::upsert(
                        $this->db,
                        'mcs_genieacs_cve_trafienia',
                        [[
                            'device_id'   => $cpe['device_id'],
                            'cve'         => $c['cve'],
                            'external_ip' => $cpe['external_ip'],
                            'model'       => $cpe['model'],
                            'firmware'    => $cpe['firmware'],
                            'kev'         => $c['kev'],
                            'epss_score' => $c['epss_score'],
                            'kategoria'   => 'cpe_cve',
                            'aktywne'     => true,
                            'pierwsze_at' => $teraz,
                            'ostatnie_at' => $teraz,
                        ]],
                        '(device_id, cve)',
                        ['external_ip = EXCLUDED.external_ip', 'model = EXCLUDED.model', 'firmware = EXCLUDED.firmware', 'kev = EXCLUDED.kev', 'epss_score = EXCLUDED.epss_score', 'aktywne = EXCLUDED.aktywne', 'ostatnie_at = EXCLUDED.ostatnie_at', 'zdjete_at = NULL'],
                    );
                }

                // Jeden incydent per urządzenie (nie per CVE) — agregacja, żeby nie zalewać dashboardu.
                if ($cve !== [] && $cpe['external_ip'] !== null && $this->matcher->czyNaszeIp($cpe['external_ip'])) {
                    $kevCount = count(array_filter($cve, static fn ($c) => $c['kev']));
                    usort($cve, static fn ($a, $b) => ($b['epss_score'] ?? 0) <=> ($a['epss_score'] ?? 0));
                    $incydenty[] = [
                        'zrodlo'           => self::ZRODLO,
                        'klucz_dedupu'     => self::ZRODLO . '|' . $cpe['device_id'],
                        'podmiot_typ'      => 'ip',
                        'podmiot'          => $cpe['external_ip'],
                        'zaobserwowano_at' => $teraz,
                        'waga'             => $kevCount > 0 ? 'critical' : 'high',
                        'wersja_wagi'      => 'v1',
                        'kategoria'        => 'cpe_cve',
                        'tytul'            => sprintf('Podatne CPE: %s %s — %d CVE (%d KEV)', $cpe['producent'], $cpe['model'], count($cve), $kevCount),
                        'payload'          => [
                            'device_id' => $cpe['device_id'],
                            'model'     => $cpe['model'],
                            'firmware'  => $cpe['firmware'],
                            'cve_count' => count($cve),
                            'kev_count' => $kevCount,
                            'top_cve'   => array_slice(array_map(static fn ($c) => $c['cve'] . ($c['kev'] ? ' [KEV]' : ''), $cve), 0, 10),
                        ],
                    ];
                }
            }

            if ($incydenty !== []) {
                $this->zapis->zapiszWiele($incydenty);
            }

            // Dezaktywacja trafień, które nie wróciły w tym przebiegu (CPE naprawione/wymienione).
            // Pusta odpowiedź GenieACS (0 urządzeń) to nie dowód naprawy — wtedy nic nie zdejmujemy.
            $zdjete = 0;
            if ($liczbaUrzadzen > 0) {
                $this->db->table('mcs_genieacs_cve_trafienia')
                    ->where('aktywne', true)
                    ->where('ostatnie_at <', $teraz)
                    ->update(['aktywne' => false, 'zdjete_at' => $teraz]);
                $zdjete = $this->db->affectedRows();
            }

            $this->db->table('mcs_genieacs_cve_stan')->where('id', 1)->update([
                'wynik'           => 'ok',
                'wynik_at'        => $teraz,
                'urzadzenia'      => $liczbaUrzadzen,
                'trafienia'       => $liczbaTrafien,
                'ostatnie_ok_at'  => $teraz,
            ]);
            $this->log('pobrano', "urządzeń: {$liczbaUrzadzen}, trafień CVE: {$liczbaTrafien}, incydentów: " . count($incydenty) . ", zdjęte: {$zdjete}");
            $this->stan->zapisz(self::ZRODLO, $this->teraz, $this->teraz + self::MIN_ODSTEP_S, 0);

            return [
                'status'     => 'ok',
                'msg'        => "urzadzenia={$liczbaUrzadzen}, trafienia={$liczbaTrafien}, incydenty=" . count($incydenty) . ", zdjęte={$zdjete}",
                'urzadzenia' => $liczbaUrzadzen,
                'trafienia'  => $liczbaTrafien,
            ];
        } catch (Throwable $e) {
            return $this->blad('wyjątek: ' . $e->getMessage(), $zapisany['bledy_z_rzedu']);
        }
    }

    /**
     * @return list<array{cve: string, kev: bool, epss_score: ?float, kev_vulnerability: ?string}>
     */
    private function pobierzKevEpss(float $minEpss, bool $kevOnly): array
    {
        $q = $this->db->table('mcs_kev_epss')
            ->select('cve, kev, epss_score, kev_vulnerability')
            ->where('kev', true);
        if (! $kevOnly) {
            $q->orWhere('epss_score >=', $minEpss);
        }

        return $q->get()->getResultArray() ?: [];
    }

    private function lmsLookupIpByMac(string $mac): ?string
    {
        try {
            return ($this->lmsDb ?? $this->lmsDbFresh())->lookupIpByMac($mac);
        } catch (\Throwable) {
            return null;
        }
    }

    private function lmsDbFresh(): \App\Libraries\Enrichment\LmsMapowanieDbClient
    {
        return \App\Libraries\Enrichment\LmsMapowanieDbClient::fromEnv();
    }

    /**
     * @return array{status: string, msg: string, urzadzenia: int, trafienia: int}
     */
    private function blad(string $msg, int $bledyZRzedu): array
    {
        $n = $bledyZRzedu + 1;
        $this->stan->zapisz(self::ZRODLO, $this->teraz, ImportHarmonogram::poBledzie($this->teraz, $n), $n);
        $this->log('blad', $msg);
        $this->db->table('mcs_genieacs_cve_stan')->where('id', 1)->update([
            'wynik'         => 'blad',
            'wynik_at'      => gmdate('Y-m-d H:i:sP', $this->teraz),
            'bledy_z_rzedu' => $n,
        ]);

        return ['status' => 'blad', 'msg' => $msg, 'urzadzenia' => 0, 'trafienia' => 0];
    }

    private function log(string $zdarzenie, string $opis): void
    {
        $this->db->table('mcs_genieacs_cve_historia')->insert([
            'at'        => gmdate('Y-m-d H:i:sP', $this->teraz),
            'zdarzenie' => $zdarzenie,
            'opis'      => mb_substr($opis, 0, 2000),
        ]);
    }
}
