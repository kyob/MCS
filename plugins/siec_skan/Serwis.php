<?php

namespace McsPluginy\siec_skan;

use App\Libraries\BladUi;
use App\Libraries\Dnsbl\DnsblNarzedzia;
use App\Libraries\IncydentZapis;
use App\Libraries\OpcjeMcs;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\Siec\CidrMatcher;
use App\Libraries\ZapisBatch;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Przebieg pluginu siec_skan: co N godzin (mcs.siecSkan.coGodzin, domyślnie 12) skanuje
 * adresy z zakresów mcs.siecSkan.cidry (tylko własny AS) na narażone usługi.
 * Wykrycia → incydenty (zrodlo=siec_skan).
 */
class Serwis
{
    public const ZRODLO = 'siec_skan';

    private const MIN_ODSTEP_S = 3600;
    private const MAX_BACKOFF_S = 86400;

    private const WAGI = [
        'open_relay'    => 'critical',
        'ntp_monlist'   => 'high',
        'open_resolver' => 'medium',
        'snmp_public'   => 'medium',
        'redis_noauth'  => 'high',
        'memcached'     => 'medium',
    ];

    private BaseConnection $db;
    private SkanerUslug $skaner;
    private IncydentZapis $zapis;
    private AsMatcher $asMatcher;

    /** @var callable(): int */
    private $zegar;

    /** @var callable(): list<string> */
    private $zbierzIp;

    /**
     * @param (callable(): list<string>)|null $zbierzIp
     */
    public function __construct(
        ?BaseConnection $db = null,
        ?SkanerUslug $skaner = null,
        ?IncydentZapis $zapis = null,
        ?AsMatcher $asMatcher = null,
        ?callable $zegar = null,
        ?callable $zbierzIp = null,
    ) {
        $this->db         = $db ?? Database::connect();
        $this->skaner     = $skaner ?? new SkanerUslug();
        $this->zapis      = $zapis ?? new IncydentZapis($this->db);
        $this->asMatcher  = $asMatcher ?? new AsMatcher();
        $this->zegar      = $zegar ?? static fn (): int => time();
        $this->zbierzIp   = $zbierzIp ?? fn (): array => $this->ipZZakresow();
    }

    /**
     * @return array{status: string, msg: string, sprawdzone?: int, wykrycia?: int, incydenty?: int}
     */
    public function uruchom(): array
    {
        $teraz = ($this->zegar)();
        $stan  = $this->stan();

        $interwal = max(1, OpcjeMcs::int('mcs.siecSkan.coGodzin')) * 3600;
        $nastepne = self::ts($stan['nastepne_po'] ?? null);
        $proba    = self::ts($stan['ostatnia_proba_at'] ?? null);
        if ($proba !== null && $teraz - $proba < min(self::MIN_ODSTEP_S, $interwal)) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, co ' . max(1, OpcjeMcs::int('mcs.siecSkan.coGodzin')) . ' h)'];
        }
        if ($nastepne !== null && $teraz < $nastepne) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (backoff po błędzie)'];
        }

        $this->zapiszStan(['ostatnia_proba_at' => self::fmt($teraz)]);

        try {
            $ips = array_values(array_unique(array_filter(array_map('trim', ($this->zbierzIp)()))));
            if ($ips === []) {
                $this->zapiszStan([
                    'ostatnie_ok_at' => self::fmt($teraz),
                    'nastepne_po'    => self::fmt($teraz + $interwal),
                    'bledy_z_rzedu'  => 0,
                    'wynik'          => 'pusto',
                    'wynik_at'       => self::fmt($teraz),
                    'wykrycia'       => 0,
                    'sprawdzone'     => 0,
                ]);
                $this->historia($teraz, 'ok', 0, 0, null);

                return ['status' => 'ok', 'msg' => 'Skan sieci: pusty zakres (mcs.siecSkan.cidry puste) — skan wyłączony', 'sprawdzone' => 0, 'wykrycia' => 0, 'incydenty' => 0];
            }

            $wiersze   = [];
            $wykrycia  = 0;
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    continue;
                }
                foreach ($this->skaner->skanujIp($ip) as $usluga => $w) {
                    $wiersze[] = ['ip' => $ip, 'usluga' => $usluga, 'otwarta' => true, 'szczegoly' => $w['szczegoly'], 'waga' => self::WAGI[$usluga] ?? 'medium'];
                    $wykrycia++;
                }
            }

            $incydenty = $this->zapiszWyniki($teraz, count($ips), $wiersze);

            $msg = sprintf('Skan sieci %s: sprawdzone=%d, wykrycia=%d, incydenty=%d', $wykrycia > 0 ? 'WYKRYCIA' : 'OK', count($ips), $wykrycia, $incydenty);

            $this->zapiszStan([
                'ostatnie_ok_at' => self::fmt($teraz),
                'nastepne_po'    => self::fmt($teraz + $interwal),
                'bledy_z_rzedu'  => 0,
                'wynik'          => $wykrycia > 0 ? 'trafienie' : 'czysto',
                'wynik_at'       => self::fmt($teraz),
                'wykrycia'       => $wykrycia,
                'sprawdzone'     => count($ips),
            ]);
            $this->historia($teraz, 'ok', count($ips), $wykrycia, null);

            return ['status' => 'ok', 'msg' => $msg, 'sprawdzone' => count($ips), 'wykrycia' => $wykrycia, 'incydenty' => $incydenty];
        } catch (\Throwable $e) {
            $bladUi = BladUi::komunikat($e, 'siec_skan pobieranie');
            $bledy  = (int) ($stan['bledy_z_rzedu'] ?? 0) + 1;
            $po     = $teraz + min(self::MAX_BACKOFF_S, $interwal * (2 ** min(10, $bledy - 1)));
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
     * IP do skanu: CIDR-y z opcji, tylko adresy należące do własnego AS.
     *
     * @return list<string>
     */
    private function ipZZakresow(): array
    {
        $cidrMatcher = new CidrMatcher();
        $out         = [];
        $raw         = OpcjeMcs::tekst('mcs.siecSkan.cidry');
        $nasze       = $this->asMatcher->cidryIpv4();
        $zakresy     = self::zakresyDoSkanu($raw, $nasze);
        if (preg_match('/(^|[\s,;])as($|[\s,;])/i', $raw) === 1) {
            $pominiete = array_values(array_filter(
                $nasze,
                static fn (string $p): bool => str_contains($p, '.') && (int) (explode('/', $p)[1] ?? 32) < 21,
            ));
            if ($pominiete !== []) {
                log_message('warning', 'siec_skan: pominięto prefixy AS z maską krótszą niż /21: ' . implode(', ', $pominiete) . '. Podaj je jako mniejsze CIDR-y.');
            }
        }
        foreach ($zakresy as $n) {
            foreach ($cidrMatcher->enumerujIpv4($n) as $ip) {
                $out[$ip] = $ip;
            }
        }

        return array_values($out);
    }

    /**
     * CIDR-y do skanu z surowej opcji mcs.siecSkan.cidry: słowo „AS” = wszystkie prefixy
     * własnego AS, inaczej pojedyncze CIDR-y — tylko IPv4, maska /21–/32, tylko zawarte
     * w prefixach własnego AS.
     *
     * @param list<string> $naszeCidry prefixy IPv4 własnego AS
     *
     * @return list<string>
     */
    public static function zakresyDoSkanu(string $raw, array $naszeCidry): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $zakresy = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $cz) {
            if ($cz === '') {
                continue;
            }
            if (strcasecmp($cz, 'AS') === 0) {
                foreach ($naszeCidry as $p) {
                    $zakresy[$p] = true;
                }
                continue;
            }
            $n = DnsblNarzedzia::normalizujCidr($cz);
            if ($n === null) {
                continue;
            }
            $nasz = false;
            foreach ($naszeCidry as $p) {
                if (DnsblNarzedzia::cidrZawieraCidr($p, $n)) {
                    $nasz = true;
                    break;
                }
            }
            if ($nasz) {
                $zakresy[$n] = true;
            }
        }

        $out = [];
        foreach (array_keys($zakresy) as $n) {
            $czesci = explode('/', $n);
            if (filter_var($czesci[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                continue; // IPv6 nie skanujemy
            }
            $maska = (int) ($czesci[1] ?? 32);
            if ($maska < 21 || $maska > 32) {
                continue;
            }
            $out[] = $n;
        }

        return $out;
    }

    /**
     * Upsert wykryć per ip+usluga + incydenty. Zwraca liczbę nowych incydentów.
     *
     * @param list<array<string, mixed>> $wiersze
     */
    private function zapiszWyniki(int $teraz, int $sprawdzone, array $wiersze): int
    {
        // zamknij poprzednie wykrycia, których nie ma w tym przebiegu
        $klucze = [];
        foreach ($wiersze as $w) {
            $klucze[$w['ip'] . '|' . $w['usluga']] = true;
        }
        $otwarte = $this->db->table('mcs_siec_skan_wyniki')->where('otwarta', true)->get()->getResultArray();
        foreach ($otwarte as $o) {
            if (! isset($klucze[$o['ip'] . '|' . $o['usluga']])) {
                $this->db->table('mcs_siec_skan_wyniki')->where('id', (int) $o['id'])->update(['otwarta' => false, 'szczegoly' => 'zamknięte w przebiegu ' . self::fmt($teraz)]);
            }
        }

        $daneIncydenty = [];
        foreach ($wiersze as $w) {
            $istnieje = $this->db->table('mcs_siec_skan_wyniki')
                ->where('ip', $w['ip'])->where('usluga', $w['usluga'])
                ->get()->getRowArray();
            $dane = ['otwarta' => true, 'szczegoly' => $w['szczegoly'], 'sprawdzone_at' => self::fmt($teraz)];
            if ($istnieje === null) {
                $this->db->table('mcs_siec_skan_wyniki')->insert($dane + ['ip' => $w['ip'], 'usluga' => $w['usluga']]);
            } else {
                $this->db->table('mcs_siec_skan_wyniki')->where('id', (int) $istnieje['id'])->update($dane);
            }
            $daneIncydenty[] = [
                'zrodlo'           => self::ZRODLO,
                'klucz_dedupu'     => self::ZRODLO . '|' . $w['ip'] . '|' . $w['usluga'],
                'podmiot_typ'      => 'ip',
                'podmiot'          => $w['ip'],
                'zaobserwowano_at' => self::fmt($teraz),
                'waga'             => $w['waga'],
                'wersja_wagi'      => 'v1',
                'kategoria'        => 'narażona usługa',
                'tytul'            => mb_substr('Narażona usługa ' . $w['usluga'] . ' na ' . $w['ip'] . ' — ' . $w['szczegoly'], 0, 255),
                'payload'          => ['ip' => $w['ip'], 'usluga' => $w['usluga'], 'szczegoly' => $w['szczegoly']],
            ];
        }

        if ($daneIncydenty === []) {
            return 0;
        }

        $wyniki = $this->zapis->zapiszWiele($daneIncydenty);

        $mapa = [];
        $i    = 0;
        foreach ($wiersze as $w) {
            $wiersz = $this->db->table('mcs_siec_skan_wyniki')
                ->where('ip', $w['ip'])->where('usluga', $w['usluga'])
                ->get()->getRowArray();
            if (is_array($wiersz)) {
                $mapa[(int) $wiersz['id']] = $wyniki[$i]['incydent_id'];
            }
            $i++;
        }
        foreach (array_chunk($mapa, 500, true) as $paczka) {
            ZapisBatch::updateCaseWhereIn($this->db, 'mcs_siec_skan_wyniki', 'incydent_id', 'id', $paczka);
        }

        return count($wyniki);
    }

    /** @return array<string, mixed> */
    public function stan(): array
    {
        $w = $this->db->table('mcs_siec_skan_stan')->where('id', 1)->get()->getRowArray();

        return is_array($w) ? $w : [];
    }

    /** @param array<string, mixed> $dane */
    private function zapiszStan(array $dane): void
    {
        $this->db->table('mcs_siec_skan_stan')->where('id', 1)->update($dane);
    }

    private function historia(int $teraz, string $status, ?int $sprawdzone, ?int $wykrycia, ?string $blad): void
    {
        $this->db->table('mcs_siec_skan_historia')->insert([
            'started_at' => self::fmt($teraz),
            'zakonczono' => self::fmt($teraz),
            'status'     => $status,
            'sprawdzone' => $sprawdzone ?? 0,
            'wykrycia'   => $wykrycia ?? 0,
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
