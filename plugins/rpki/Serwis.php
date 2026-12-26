<?php

namespace McsPluginy\rpki;

use App\Libraries\BladUi;
use App\Libraries\IncydentZapis;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\ZapisBatch;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Przebieg pluginu rpki: raz na 1 h walidacja ROA (RIPEstat/routinator) + widoczność RIS
 * dla każdego prefiksu własnego AS (as_cidry). Timeout/błąd API na jednym prefiksie nie
 * przerywa reszty — zapisujemy udane, w msg raportujemy API błędy. Wyjątek: brak odpowiedzi
 * HTTP dla dwóch prefiksów z rzędu (usługa milczy) przerywa pętlę — reszta czeka na następny przebieg.
 *
 * Problem per prefiks: RPKI invalid (critical, hijack), brak ogłoszenia w BGP (high),
 * widoczność RIS < 50% peerów (high). Problemy → incydenty.
 */
class Serwis
{
    public const ZRODLO = 'rpki';

    /** Jeden stale wolny prefiks nie może wstrzymać następnych; dwa z rzędu = usługa milczy. */
    private const MAX_MILCZACYCH_Z_RZEDU = 2;
    private const MIN_ODSTEP_S = 3600;
    private const MAX_BACKOFF_S = 86400;

    private BaseConnection $db;
    private Klient $klient;
    private IncydentZapis $zapis;

    /** @var callable(): int */
    private $zegar;

    /** @var callable(): list<string> */
    private $naszeCidry;

    /** @var callable(): int */
    private $naszAsn;

    /**
     * @param (callable(): list<string>)|null $naszeCidry
     */
    public function __construct(
        ?BaseConnection $db = null,
        ?Klient $klient = null,
        ?IncydentZapis $zapis = null,
        ?callable $zegar = null,
        ?callable $naszeCidry = null,
        ?callable $naszAsn = null,
    ) {
        $this->db         = $db ?? Database::connect();
        $this->klient     = $klient ?? Klient::fromOpcje();
        $this->zapis      = $zapis ?? new IncydentZapis($this->db);
        $this->zegar      = $zegar ?? static fn (): int => time();
        $this->naszeCidry = $naszeCidry ?? static fn (): array => (new AsMatcher())->cidry();
        $this->naszAsn    = $naszAsn ?? static fn (): int => (int) AsMatcher::asn();
    }

    /**
     * @return array{status: string, msg: string, prefiksy?: int, problemy?: int, incydenty?: int}
     */
    public function uruchom(): array
    {
        $teraz = ($this->zegar)();
        $stan  = $this->stan();

        $nastepne = self::ts($stan['nastepne_po'] ?? null);
        $proba    = self::ts($stan['ostatnia_proba_at'] ?? null);
        if ($proba !== null && $teraz - $proba < self::MIN_ODSTEP_S) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, raz na 1 h)'];
        }
        if ($nastepne !== null && $teraz < $nastepne) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (backoff po błędzie)'];
        }

        $this->zapiszStan(['ostatnia_proba_at' => self::fmt($teraz)]);

        $zapisanoPrefiksy  = null;
        $zapisanoIncydenty = null;

        try {
            $cidry = array_values(array_filter(array_map('trim', ($this->naszeCidry)())));
            if ($cidry === []) {
                throw new \RuntimeException('rpki: brak prefiksów w as_cidry — nie ma czego walidować');
            }
            $asn = 'AS' . ($this->naszAsn)();

            $problemy = 0;
            $wiersze  = [];
            $bledyApi = [];
            $przerwano = '';
            $milczace  = 0;
            foreach (array_values($cidry) as $nr => $prefix) {
                $roa = $this->klient->walidacjaRoa($asn, $prefix);
                if (! $roa['ok']) {
                    $bledyApi[] = 'RIPEstat rpki-validation ' . $prefix . ': ' . $roa['blad'];
                    $milczace   = empty($roa['transport']) ? 0 : $milczace + 1;
                    if ($milczace >= self::MAX_MILCZACYCH_Z_RZEDU) {
                        $przerwano = self::opisPrzerwania(count($cidry) - $nr - 1);
                        break;
                    }
                    continue;
                }
                $rs = $this->klient->routingStatus($prefix);
                if (! $rs['ok']) {
                    $bledyApi[] = 'RIPEstat routing-status ' . $prefix . ': ' . $rs['blad'];
                    $milczace   = empty($rs['transport']) ? 0 : $milczace + 1;
                    if ($milczace >= self::MAX_MILCZACYCH_Z_RZEDU) {
                        $przerwano = self::opisPrzerwania(count($cidry) - $nr - 1);
                        break;
                    }
                    continue;
                }

                $milczace = 0;
                [$problem, $opis, $waga, $kategoria, $kluczProblemu] = $this->ocen($roa, $rs);
                if ($problem) {
                    $problemy++;
                }
                $wiersze[] = [
                    'prefix'        => $prefix,
                    'rpki_status'   => $roa['status'],
                    'roa_origin'    => $roa['roa_origin'],
                    'roa_maxlen'    => $roa['roa_maxlen'],
                    'announced'     => $rs['announced'],
                    'ris_peers'     => $rs['ris_peers'],
                    'ris_total'     => $rs['ris_total'],
                    'problem'       => $problem,
                    'problem_opis'  => $opis,
                    'klucz_problemu' => $kluczProblemu,
                    'waga'          => $waga,
                    'kategoria'     => $kategoria,
                    'sprawdzone_at' => self::fmt($teraz),
                    'payload_json'  => json_encode(['roa' => $roa, 'routing' => $rs], JSON_UNESCAPED_UNICODE),
                ];
            }

            if ($wiersze === []) {
                throw new \RuntimeException(
                    $bledyApi !== []
                        ? implode('; ', $bledyApi) . $przerwano
                        : 'rpki: brak wyników walidacji',
                );
            }

            $incydenty = $this->zapiszPrefiksy($teraz, $wiersze);
            $zapisanoPrefiksy  = count($wiersze);
            $zapisanoIncydenty = $incydenty;
            if ($bledyApi !== []) {
                throw new \RuntimeException(sprintf(
                    'rpki: API błędy=%d (%s)%s',
                    count($bledyApi),
                    implode('; ', array_slice($bledyApi, 0, 3)),
                    $przerwano,
                ));
            }

            $msg = sprintf(
                'RPKI %s: prefiksy=%d, problemy=%d, incydenty=%d (ASN %s)',
                $problemy > 0 ? 'PROBLEM' : 'OK',
                count($wiersze),
                $problemy,
                $incydenty,
                $asn,
            );
            $this->zapiszStan([
                'ostatnie_ok_at' => self::fmt($teraz),
                'nastepne_po'    => self::fmt($teraz + self::MIN_ODSTEP_S),
                'bledy_z_rzedu'  => 0,
                'wynik'          => $problemy > 0 ? 'trafienie' : 'czysto',
                'wynik_at'       => self::fmt($teraz),
                'problemy'       => $problemy,
                'prefiksy'       => count($wiersze),
            ]);
            $this->historia($teraz, 'ok', count($wiersze), $problemy, null);

            return ['status' => 'ok', 'msg' => $msg, 'prefiksy' => count($wiersze), 'problemy' => $problemy, 'incydenty' => $incydenty];
        } catch (\Throwable $e) {
            $bladUi = BladUi::komunikat($e, 'rpki pobieranie');
            $bledy  = (int) ($stan['bledy_z_rzedu'] ?? 0) + 1;
            $po     = $teraz + min(self::MAX_BACKOFF_S, self::MIN_ODSTEP_S * (2 ** min(10, $bledy - 1)));
            $this->zapiszStan([
                'bledy_z_rzedu'   => $bledy,
                'ostatni_blad'    => mb_substr($bladUi, 0, 1000),
                'ostatni_blad_at' => self::fmt($teraz),
                'nastepne_po'     => self::fmt($po),
            ]);

            $historiaPrefiksy  = null;
            $historiaProblemy  = null;
            $msg               = $bladUi;
            if ($zapisanoPrefiksy !== null) {
                $historiaPrefiksy = $zapisanoPrefiksy;
                $historiaProblemy = $problemy ?? null;
                $msg .= sprintf(' — zapisano prefiksy=%d, incydenty=%d', $zapisanoPrefiksy, $zapisanoIncydenty ?? 0);
            } else {
                $msg .= ' — wynik bez zmian';
            }
            $msg .= ', ponowna próba po ' . gmdate('Y-m-d H:i', $po) . ' UTC';

            $this->historia($teraz, 'blad', $historiaPrefiksy, $historiaProblemy, $bladUi);

            return ['status' => 'blad', 'msg' => $msg];
        }
    }

    private static function opisPrzerwania(int $pominiete): string
    {
        return $pominiete > 0 ? ' — RIPEstat nie odpowiada, niesprawdzone prefiksy: ' . $pominiete : '';
    }

    /**
     * Ocena wyniku per prefiks: problem, opis, waga, kategoria i stabilny klucz deduplikacji.
     *
     * @param array{status: ?string} $roa
     * @param array{announced: ?bool, ris_peers: ?int, ris_total: ?int} $rs
     *
     * @return array{0: bool, 1: string, 2: string, 3: string, 4: string}
     */
    public function ocen(array $roa, array $rs): array
    {
        $status = (string) ($roa['status'] ?? '');
        if ($status === 'invalid') {
            $opis = 'RPKI invalid (ROA nie pokrywa ogłoszenia)';

            return [true, $opis, 'critical', 'hijack', $opis];
        }
        if ($rs['announced'] === false) {
            $opis = 'prefiks nieogłoszony w BGP (brak w RIS)';

            return [true, $opis, 'high', 'hijack', $opis];
        }
        $peers = $rs['ris_peers'];
        $total = $rs['ris_total'];
        if ($peers !== null && $total !== null && $total > 0 && $peers * 2 < $total) {
            return [true, sprintf('niska widoczność RIS: %d/%d peerów', $peers, $total), 'high', 'other', 'niska widoczność RIS'];
        }
        if ($status === 'not_found') {
            // Brak ROA nie jest incydentem sam w sobie (wielu ISP nie ma ROA), ale warto wiedzieć — bez incydentu.
            return [false, 'brak ROA (not_found)', '', '', 'brak ROA (not_found)'];
        }

        return [false, '', '', '', ''];
    }

    /**
     * Upsert per prefiks + incydenty dla problemów.
     *
     * @param list<array<string, mixed>> $wiersze
     */
    private function zapiszPrefiksy(int $teraz, array $wiersze): int
    {
        $daneIncydenty = [];
        foreach ($wiersze as $w) {
            $istnieje = $this->db->table('mcs_rpki_prefiksy')->where('prefix', $w['prefix'])->get()->getRowArray();
            $dane = [
                'rpki_status'   => $w['rpki_status'],
                'roa_origin'    => $w['roa_origin'],
                'roa_maxlen'    => $w['roa_maxlen'],
                'announced'     => $w['announced'],
                'ris_peers'     => $w['ris_peers'],
                'ris_total'     => $w['ris_total'],
                'problem'       => $w['problem'],
                'problem_opis'  => $w['problem_opis'],
                'sprawdzone_at' => $w['sprawdzone_at'],
                'payload_json'  => $w['payload_json'],
            ];
            if ($istnieje === null) {
                $this->db->table('mcs_rpki_prefiksy')->insert($dane + ['prefix' => $w['prefix']]);
            } else {
                $this->db->table('mcs_rpki_prefiksy')->where('id', (int) $istnieje['id'])->update($dane);
            }
            if ($w['problem']) {
                $daneIncydenty[] = [
                    'zrodlo'           => self::ZRODLO,
                    'klucz_dedupu'     => self::ZRODLO . '|' . $w['prefix'] . '|' . $w['klucz_problemu'],
                    'podmiot_typ'      => 'prefix',
                    'podmiot'          => (string) $w['prefix'],
                    'zaobserwowano_at' => self::fmt($teraz),
                    'waga'             => $w['waga'],
                    'wersja_wagi'      => 'v1',
                    'kategoria'        => $w['kategoria'],
                    'tytul'            => mb_substr('RPKI problem: ' . $w['prefix'] . ' — ' . $w['problem_opis'], 0, 255),
                    'payload'          => json_decode((string) $w['payload_json'], true) ?: [],
                ];
            }
        }

        if ($daneIncydenty === []) {
            return 0;
        }

        $wyniki = $this->zapis->zapiszWiele($daneIncydenty);

        $mapa = [];
        $i    = 0;
        foreach ($wiersze as $w) {
            if (! $w['problem']) {
                continue;
            }
            $wiersz = $this->db->table('mcs_rpki_prefiksy')->where('prefix', $w['prefix'])->get()->getRowArray();
            if (is_array($wiersz)) {
                $mapa[(int) $wiersz['id']] = $wyniki[$i]['incydent_id'];
            }
            $i++;
        }
        foreach (array_chunk($mapa, 500, true) as $paczka) {
            ZapisBatch::updateCaseWhereIn($this->db, 'mcs_rpki_prefiksy', 'incydent_id', 'id', $paczka);
        }

        return count($wyniki);
    }

    /** @return array<string, mixed> */
    public function stan(): array
    {
        $w = $this->db->table('mcs_rpki_stan')->where('id', 1)->get()->getRowArray();

        return is_array($w) ? $w : [];
    }

    /** @param array<string, mixed> $dane */
    private function zapiszStan(array $dane): void
    {
        $this->db->table('mcs_rpki_stan')->where('id', 1)->update($dane);
    }

    private function historia(int $teraz, string $status, ?int $prefiksy, ?int $problemy, ?string $blad): void
    {
        $this->db->table('mcs_rpki_historia')->insert([
            'started_at' => self::fmt($teraz),
            'zakonczono' => self::fmt($teraz),
            'status'     => $status,
            'prefiksy'   => $prefiksy ?? 0,
            'problemy'   => $problemy ?? 0,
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
