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

    /** true, gdy listę IP wstrzyknięto w konstruktorze (testy) — bez walidacji zakresu z opcji */
    private bool $zbierzIpWlasny;

    /** Budżet czasu jednego przebiegu crona (s) — po jego przekroczeniu skan kończy porcję i przesuwa kursor. */
    private int $budzetS;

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
        int $budzetS = 60,
    ) {
        $this->db              = $db ?? Database::connect();
        $this->skaner          = $skaner ?? new SkanerUslug();
        $this->zapis           = $zapis ?? new IncydentZapis($this->db);
        $this->asMatcher       = $asMatcher ?? new AsMatcher();
        $this->zegar           = $zegar ?? static fn (): int => time();
        $this->zbierzIpWlasny  = $zbierzIp !== null;
        $this->zbierzIp        = $zbierzIp ?? fn (): array => $this->ipZZakresow();
        $this->budzetS         = $budzetS;
    }

    /**
     * @return array{status: string, msg: string, sprawdzone?: int, wykrycia?: int, incydenty?: int}
     */
    public function uruchom(): array
    {
        $teraz = ($this->zegar)();
        $stan  = $this->stan();

        // Niepasujący zakres w opcji — jasny błąd od razu, przed harmonogramem, bez zapisu stanu.
        if (! $this->zbierzIpWlasny) {
            $raw = trim(OpcjeMcs::tekst('mcs.siecSkan.cidry'));
            if ($raw !== '' && self::zakresyDoSkanu($raw, $this->asMatcher->cidryIpv4(), AsMatcher::asn()) === []) {
                return [
                    'status' => 'blad',
                    'msg'    => 'siec_skan: zakres „' . mb_substr($raw, 0, 80) . '” nie pasuje do własnego AS. Wpisz „AS” albo CIDR-y /21–/32 z własnego AS.',
                ];
            }
        }

        $coGodzin = max(1, OpcjeMcs::int('mcs.siecSkan.coGodzin'));
        $interwal = $coGodzin * 3600;
        $kursor   = $stan['kursor_ip'] ?? null;
        $wToku    = is_string($kursor) && $kursor !== '';
        $bledy    = (int) ($stan['bledy_z_rzedu'] ?? 0);
        $nastepne = self::ts($stan['nastepne_po'] ?? null);

        // Backoff po błędzie respektujemy zawsze (także w trakcie przebiegu).
        if ($bledy > 0 && $nastepne !== null && $teraz < $nastepne) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (backoff po błędzie)'];
        }
        // Warunek „raz na N godzin” pomijamy w trakcie przebiegu, żeby kolejny cron kontynuował od kursora.
        if (! $wToku) {
            $proba = self::ts($stan['ostatnia_proba_at'] ?? null);
            if ($proba !== null && $teraz - $proba < min(self::MIN_ODSTEP_S, $interwal)) {
                return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, co ' . $coGodzin . ' h)'];
            }
            if ($nastepne !== null && $teraz < $nastepne) {
                return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, co ' . $coGodzin . ' h)'];
            }
        }

        $this->zapiszStan(['ostatnia_proba_at' => self::fmt($teraz)]);

        try {
            $wszystkieIp = $this->listaIp();
            if ($wszystkieIp === [] && ! $wToku) {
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

            if ($wToku) {
                $przebiegOd  = self::ts($stan['przebieg_od'] ?? null) ?? $teraz;
                $kursorLong  = sprintf('%u', ip2long($kursor));
                $ips         = array_values(array_filter(
                    $wszystkieIp,
                    static fn (string $ip): bool => sprintf('%u', ip2long($ip)) > $kursorLong
                ));
            } else {
                $przebiegOd = $teraz;
                $this->zapiszStan(['przebieg_od' => self::fmt($teraz)]);
                $ips = $wszystkieIp;
            }

            // Porcja: grupy po ROWNOLEGLE_IP, aż skończą się IP albo minie budżet czasu
            // (mierzony wstrzykniętym zegarem; zawsze co najmniej jedna grupa).
            $czasStart = ($this->zegar)();
            $grupy     = array_chunk($ips, SkanerUslug::ROWNOLEGLE_IP);
            $wiersze   = [];
            $skanowane = [];
            $wykryciaPorcji = 0;
            $indeks    = 0;
            foreach ($grupy as $grupa) {
                if ($indeks > 0 && ($this->zegar)() - $czasStart >= $this->budzetS) {
                    break;
                }
                $wynikiGrupy = $this->skaner->skanujWiele($grupa);
                foreach ($grupa as $ip) {
                    $skanowane[] = $ip;
                    foreach ($wynikiGrupy[$ip] ?? [] as $usluga => $w) {
                        $wiersze[] = ['ip' => $ip, 'usluga' => $usluga, 'otwarta' => true, 'szczegoly' => $w['szczegoly'], 'waga' => self::WAGI[$usluga] ?? 'medium'];
                        $wykryciaPorcji++;
                    }
                }
                $indeks++;
            }
            $koniec = $indeks >= count($grupy);

            // Zapis wyników przed przesunięciem kursora.
            $incydenty = $this->zapiszWyniki($teraz, $wiersze, $skanowane, $koniec, $wszystkieIp);

            if (! $koniec) {
                $nowyKursor = (string) end($skanowane);
                $this->zapiszStan(['kursor_ip' => $nowyKursor]);
                $kursorLong = sprintf('%u', ip2long($nowyKursor));
                $zrobione   = 0;
                foreach ($wszystkieIp as $ip) {
                    if (sprintf('%u', ip2long($ip)) > $kursorLong) {
                        break;
                    }
                    $zrobione++;
                }

                return [
                    'status'     => 'ok',
                    'msg'        => sprintf('Skan sieci w toku: %d z %d IP, wykrycia w porcji=%d', $zrobione, count($wszystkieIp), $wykryciaPorcji),
                    'sprawdzone' => $zrobione,
                    'wykrycia'   => $wykryciaPorcji,
                ];
            }

            // Koniec pełnego przebiegu (także gdy kursor był ustawiony, a za nim nie ma już IP).
            $wykrycia = (int) $this->db->table('mcs_siec_skan_wyniki')->where('otwarta', true)->countAllResults();
            $this->zapiszStan([
                'kursor_ip'      => null,
                'ostatnie_ok_at' => self::fmt($teraz),
                'nastepne_po'    => self::fmt(max($teraz, $przebiegOd + $interwal)),
                'bledy_z_rzedu'  => 0,
                'wynik'          => $wykrycia > 0 ? 'trafienie' : 'czysto',
                'wynik_at'       => self::fmt($teraz),
                'wykrycia'       => $wykrycia,
                'sprawdzone'     => count($wszystkieIp),
            ]);
            $this->historia($teraz, 'ok', count($wszystkieIp), $wykrycia, null, $przebiegOd);

            $msg = sprintf('Skan sieci %s: sprawdzone=%d, wykrycia=%d, incydenty=%d', $wykrycia > 0 ? 'WYKRYCIA' : 'OK', count($wszystkieIp), $wykrycia, $incydenty);

            return ['status' => 'ok', 'msg' => $msg, 'sprawdzone' => count($wszystkieIp), 'wykrycia' => $wykrycia, 'incydenty' => $incydenty];
        } catch (\Throwable $e) {
            // Kursor zostaje — po backoffie skan idzie dalej od tego miejsca.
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
     * Lista IP do skanu: tylko poprawne IPv4, unikalne, posortowane rosnąco po adresie.
     *
     * @return list<string>
     */
    private function listaIp(): array
    {
        $ips = [];
        foreach (($this->zbierzIp)() as $ip) {
            $ip = trim((string) $ip);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                continue;
            }
            $ips[$ip] = $ip;
        }
        $out = array_values($ips);
        usort($out, static fn (string $a, string $b): int => sprintf('%u', ip2long($a)) <=> sprintf('%u', ip2long($b)));

        return $out;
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
        $asn         = AsMatcher::asn();
        $zakresy     = self::zakresyDoSkanu($raw, $nasze, $asn);
        if (preg_match('/(^|[\s,;])(AS' . $asn . '|AS|' . $asn . ')($|[\s,;])/i', $raw) === 1) {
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
     * CIDR-y do skanu z surowej opcji mcs.siecSkan.cidry: token „AS”, a także „AS<numer>”
     * i sam „<numer>” (gdy numer równa się $asn) = wszystkie prefixy własnego AS;
     * obcy numer AS jest ignorowany. Inaczej pojedyncze CIDR-y — tylko IPv4, maska /21–/32,
     * tylko zawarte w prefixach własnego AS. Wywołanie bez $asn (ptr_check) działa jak dotąd.
     *
     * @param list<string> $naszeCidry prefixy IPv4 własnego AS
     *
     * @return list<string>
     */
    public static function zakresyDoSkanu(string $raw, array $naszeCidry, ?int $asn = null): array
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
            $calyAs = strcasecmp($cz, 'AS') === 0;
            if (! $calyAs && $asn !== null && preg_match('/^(?:AS)?(\d+)$/i', $cz, $m) === 1) {
                if ((int) $m[1] !== $asn) {
                    continue; // obcy numer AS — ignorowany
                }
                $calyAs = true;
            }
            if ($calyAs) {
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
     * Zamykanie wykryć (otwarta=false): po porcji tylko dla IP z tej porcji, których
     * usługi nie wykryto; na końcu pełnego przebiegu także dla IP spoza aktualnej listy.
     *
     * @param list<array<string, mixed>> $wiersze
     * @param list<string>               $ipPorcji      IP przeskanowane w tej porcji
     * @param bool                       $koniecPrzebiegu czy to ostatnia porcja pełnego przebiegu
     * @param list<string>               $wszystkieIp   cała aktualna lista IP
     */
    private function zapiszWyniki(int $teraz, array $wiersze, array $ipPorcji, bool $koniecPrzebiegu, array $wszystkieIp): int
    {
        $klucze = [];
        foreach ($wiersze as $w) {
            $klucze[$w['ip'] . '|' . $w['usluga']] = true;
        }
        $porcja = array_flip($ipPorcji);
        $lista  = array_flip($wszystkieIp);
        $otwarte = $this->db->table('mcs_siec_skan_wyniki')->where('otwarta', true)->get()->getResultArray();
        foreach ($otwarte as $o) {
            if (isset($klucze[$o['ip'] . '|' . $o['usluga']])) {
                continue;
            }
            $wPorcji = isset($porcja[$o['ip']]);
            if (! $wPorcji && ! ($koniecPrzebiegu && ! isset($lista[$o['ip']]))) {
                continue;
            }
            $this->db->table('mcs_siec_skan_wyniki')->where('id', (int) $o['id'])->update(['otwarta' => false, 'szczegoly' => 'zamknięte w przebiegu ' . self::fmt($teraz)]);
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

    private function historia(int $teraz, string $status, ?int $sprawdzone, ?int $wykrycia, ?string $blad, ?int $startedAt = null): void
    {
        $this->db->table('mcs_siec_skan_historia')->insert([
            'started_at' => self::fmt($startedAt ?? $teraz),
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
