<?php

namespace McsPluginy\ripe_audit;

use App\Libraries\BladUi;
use App\Libraries\IncydentZapis;
use App\Libraries\OpcjeMcs;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\ZapisBatch;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Przebieg pluginu ripe_audit: raz na 12 h audyt obiektów RIPE DB dla ASN z opcji
 * mcs.ripeAudit.asn (puste = własny AS z mcs.as.asn).
 *
 * Sprawdza: aut-num/org bez abuse-c (high), inetnum bez descr (low), route bez descr (low),
 * route RPKI invalid (critical) / brak ROA (medium). Problemy → incydenty (zrodlo=ripe_audit).
 */
class Serwis
{
    public const ZRODLO = 'ripe_audit';

    private const MIN_ODSTEP_S = 43200; // 12 h
    private const MAX_BACKOFF_S = 86400;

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
        $this->db      = $db ?? Database::connect();
        $this->klient  = $klient ?? new Klient();
        $this->zapis   = $zapis ?? new IncydentZapis($this->db);
        $this->zegar   = $zegar ?? static fn (): int => time();
        $this->asn     = $asn ?? static fn (): int => self::asnZOpcji();
    }

    public static function asnZOpcji(): int
    {
        $v = trim(OpcjeMcs::tekst('mcs.ripeAudit.asn'));
        $v = preg_replace('/^AS/i', '', $v) ?? $v;
        if (preg_match('/^\d{1,10}$/', $v) === 1 && (int) $v >= 1) {
            return (int) $v;
        }

        return AsMatcher::asn();
    }

    /**
     * @return array{status: string, msg: string, obiekty?: int, problemy?: int, incydenty?: int}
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
            $asn = ($this->asn)();
            if ($asn < 1) {
                throw new \RuntimeException('ripe_audit: nieprawidłowy ASN: ' . $asn);
            }

            $wiersze = $this->zbierzObiekty($asn);
            if ($wiersze === []) {
                throw new \RuntimeException('ripe_audit: brak obiektów RIPE dla AS' . $asn);
            }

            $problemy  = 0;
            foreach ($wiersze as $w) {
                if ($w['problem']) {
                    $problemy++;
                }
            }

            $incydenty = $this->zapiszObiekty($asn, $teraz, $wiersze);

            $msg = sprintf(
                'RIPE audyt AS%d %s: obiekty=%d, problemy=%d, incydenty=%d',
                $asn,
                $problemy > 0 ? 'PROBLEM' : 'OK',
                count($wiersze),
                $problemy,
                $incydenty,
            );

            $this->zapiszStan([
                'asn'            => $asn,
                'ostatnie_ok_at' => self::fmt($teraz),
                'nastepne_po'    => self::fmt($teraz + self::MIN_ODSTEP_S),
                'bledy_z_rzedu'  => 0,
                'wynik'          => $problemy > 0 ? 'trafienie' : 'czysto',
                'wynik_at'       => self::fmt($teraz),
                'problemy'       => $problemy,
                'obiekty'        => count($wiersze),
            ]);
            $this->historia($teraz, 'ok', $asn, count($wiersze), $problemy, null);

            return ['status' => 'ok', 'msg' => $msg, 'obiekty' => count($wiersze), 'problemy' => $problemy, 'incydenty' => $incydenty];
        } catch (\Throwable $e) {
            $bladUi = BladUi::komunikat($e, 'ripe_audit pobieranie');
            $bledy  = (int) ($stan['bledy_z_rzedu'] ?? 0) + 1;
            $po     = $teraz + min(self::MAX_BACKOFF_S, self::MIN_ODSTEP_S * (2 ** min(10, $bledy - 1)));
            $this->zapiszStan([
                'bledy_z_rzedu'   => $bledy,
                'ostatni_blad'    => mb_substr($bladUi, 0, 1000),
                'ostatni_blad_at' => self::fmt($teraz),
                'nastepne_po'     => self::fmt($po),
            ]);
            $this->historia($teraz, 'blad', ($this->asn)(), null, null, $bladUi);

            return ['status' => 'blad', 'msg' => $bladUi . ' — wynik bez zmian, ponowna próba po ' . gmdate('Y-m-d H:i', $po) . ' UTC'];
        }
    }

    /**
     * Zbiera i ocenia wszystkie obiekty AS: aut-num, org, inetnumy, route'y (+ROA).
     *
     * @return list<array{typ: string, klucz: string, descr: ?string, abuse_c: ?string, roa_status: ?string, problem: bool, problem_opis: string, waga: string, kategoria: string}>
     */
    public function zbierzObiekty(int $asn): array
    {
        $wiersze = [];

        $aut = $this->klient->autNum($asn);
        if (! $aut['ok']) {
            throw new \RuntimeException('RIPE aut-num AS' . $asn . ': ' . $aut['blad']);
        }
        $abuseOrg = null;
        if ($aut['org'] !== null && $aut['org'] !== '') {
            $o = $this->klient->abuseCOrga($aut['org']);
            if (! $o['ok']) {
                throw new \RuntimeException('RIPE organisation ' . $aut['org'] . ': ' . $o['blad']);
            }
            $abuseOrg = $o['abuse_c'];
        }
        $abuseAut = $aut['abuse_c'] ?? $abuseOrg;
        $wiersze[] = $this->ocenObiekt('aut-num', 'AS' . $asn, null, $abuseAut, null);

        $inet = $this->klient->inetnumyOrga($aut['org'] ?? '');
        if (! $inet['ok']) {
            throw new \RuntimeException('RIPE inetnumy org ' . ($aut['org'] ?? '?') . ': ' . $inet['blad']);
        }
        foreach ($inet['obiekty'] as $i) {
            $wiersze[] = $this->ocenObiekt('inetnum', $i['zakres'], $i['descr'], $i['abuse_c'] ?? $abuseOrg, null);
        }

        $routes = $this->klient->routeAsa($asn);
        if (! $routes['ok']) {
            throw new \RuntimeException('RIPE route AS' . $asn . ': ' . $routes['blad']);
        }
        foreach ($routes['obiekty'] as $rt) {
            $roa = $this->klient->roa($asn, $rt['prefix']);
            if (! $roa['ok']) {
                throw new \RuntimeException('RIPEstat rpki-validation ' . $rt['prefix'] . ': ' . $roa['blad']);
            }
            $wiersze[] = $this->ocenObiekt($rt['typ'] === 'route6' ? 'route' : 'route', $rt['prefix'], $rt['descr'], null, $roa['status']);
        }

        return $wiersze;
    }

    /**
     * Ocena jednego obiektu: problem, opis, waga.
     *
     * @return array{typ: string, klucz: string, descr: ?string, abuse_c: ?string, roa_status: ?string, problem: bool, problem_opis: string, waga: string, kategoria: string}
     */
    public function ocenObiekt(string $typ, string $klucz, ?string $descr, ?string $abuseC, ?string $roaStatus): array
    {
        $bazowe = ['typ' => $typ, 'klucz' => $klucz, 'descr' => $descr, 'abuse_c' => $abuseC, 'roa_status' => $roaStatus, 'problem' => false, 'problem_opis' => '', 'waga' => '', 'kategoria' => 'ripe'];

        // priorytety: abuse-c > RPKI invalid > brak ROA > pusty descr; jeden problem na obiekt
        // abuse-c: pusty string LUB nieobecny atrybut (Klient zwraca null). Null liczy się jako
        // brak tylko dla aut-num/org (zgodnie z docblockiem klasy); route przekazuje null celowo
        // (atrybut niebadany), a inetnum dziedziczy abuse-c org-a — semantyka route/inetnum bez zmian.
        $brakAbuseC = $abuseC === null
            ? in_array($typ, ['aut-num', 'org'], true)
            : trim($abuseC) === '';
        if ($brakAbuseC) {
            return array_merge($bazowe, ['problem' => true, 'problem_opis' => 'brak abuse-c', 'waga' => 'high', 'kategoria' => 'abuse']);
        }
        if ($roaStatus === 'invalid') {
            return array_merge($bazowe, ['problem' => true, 'problem_opis' => 'RPKI invalid (ROA nie pokrywa ogłoszenia)', 'waga' => 'critical', 'kategoria' => 'hijack']);
        }
        if ($roaStatus !== null && $roaStatus !== 'valid') {
            return array_merge($bazowe, ['problem' => true, 'problem_opis' => 'brak ROA (' . $roaStatus . ')', 'waga' => 'medium', 'kategoria' => 'hijack']);
        }
        if ($typ !== 'aut-num' && trim((string) $descr) === '') {
            // descr null (brak atrybutu w RIPE) też liczy się jako pusty dla inetnum/route
            return array_merge($bazowe, ['problem' => true, 'problem_opis' => 'pusty descr', 'waga' => 'low', 'kategoria' => 'ripe']);
        }

        return $bazowe;
    }

    /**
     * Upsert per obiekt + incydenty dla problemów. Zwraca liczbę nowych incydentów.
     *
     * @param list<array<string, mixed>> $wiersze
     */
    private function zapiszObiekty(int $asn, int $teraz, array $wiersze): int
    {
        $daneIncydenty = [];
        foreach ($wiersze as $w) {
            $istnieje = $this->db->table('mcs_ripe_audit_obiekty')
                ->where('asn', $asn)->where('typ', $w['typ'])->where('klucz', $w['klucz'])
                ->get()->getRowArray();
            $dane = [
                'descr'         => $w['descr'],
                'abuse_c'       => $w['abuse_c'],
                'roa_status'    => $w['roa_status'],
                'problem'       => $w['problem'],
                'problem_opis'  => $w['problem_opis'],
                'sprawdzone_at' => self::fmt($teraz),
            ];
            if ($istnieje === null) {
                $this->db->table('mcs_ripe_audit_obiekty')->insert($dane + ['asn' => $asn, 'typ' => $w['typ'], 'klucz' => $w['klucz']]);
            } else {
                $this->db->table('mcs_ripe_audit_obiekty')->where('id', (int) $istnieje['id'])->update($dane);
            }
            if ($w['problem']) {
                $daneIncydenty[] = [
                    'zrodlo'           => self::ZRODLO,
                    'klucz_dedupu'     => self::ZRODLO . '|' . $asn . '|' . $w['typ'] . '|' . $w['klucz'] . '|' . $w['problem_opis'],
                    'podmiot_typ'      => 'ripe_' . $w['typ'],
                    'podmiot'          => 'AS' . $asn . ' ' . $w['klucz'],
                    'zaobserwowano_at' => self::fmt($teraz),
                    'waga'             => $w['waga'],
                    'wersja_wagi'      => 'v1',
                    'kategoria'        => $w['kategoria'],
                    'tytul'            => mb_substr('RIPE ' . $w['typ'] . ' ' . $w['klucz'] . ': ' . $w['problem_opis'], 0, 255),
                    'payload'          => ['asn' => $asn, 'typ' => $w['typ'], 'klucz' => $w['klucz'], 'roa_status' => $w['roa_status']],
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
            $wiersz = $this->db->table('mcs_ripe_audit_obiekty')
                ->where('asn', $asn)->where('typ', $w['typ'])->where('klucz', $w['klucz'])
                ->get()->getRowArray();
            if (is_array($wiersz)) {
                $mapa[(int) $wiersz['id']] = $wyniki[$i]['incydent_id'];
            }
            $i++;
        }
        foreach (array_chunk($mapa, 500, true) as $paczka) {
            ZapisBatch::updateCaseWhereIn($this->db, 'mcs_ripe_audit_obiekty', 'incydent_id', 'id', $paczka);
        }

        return count($wyniki);
    }

    /** @return array<string, mixed> */
    public function stan(): array
    {
        $w = $this->db->table('mcs_ripe_audit_stan')->where('id', 1)->get()->getRowArray();

        return is_array($w) ? $w : [];
    }

    /** @param array<string, mixed> $dane */
    private function zapiszStan(array $dane): void
    {
        $this->db->table('mcs_ripe_audit_stan')->where('id', 1)->update($dane);
    }

    private function historia(int $teraz, string $status, int $asn, ?int $obiekty, ?int $problemy, ?string $blad): void
    {
        $this->db->table('mcs_ripe_audit_historia')->insert([
            'started_at' => self::fmt($teraz),
            'zakonczono' => self::fmt($teraz),
            'status'     => $status,
            'asn'        => $asn,
            'obiekty'    => $obiekty ?? 0,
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
