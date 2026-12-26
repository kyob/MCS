<?php

namespace McsPluginy\ptr_check;

use App\Libraries\BladUi;
use App\Libraries\IncydentZapis;
use App\Libraries\OpcjeMcs;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\Siec\CidrMatcher;
use App\Libraries\Siec\PtrResolver;
use App\Libraries\ZapisBatch;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Przebieg pluginu ptr_check: raz na 6 h walidacja PTR dla własnych adresów IP klientów
 * (mcs_enrichment_lms, IPv4, opcjonalnie tylko własne AS).
 *
 * Dla każdego IP: reverse (PTR), potem forward PTR → IP i porównanie z oryginałem.
 * Status: ok | brak_ptr (brak rekordu PTR) | mismatch (forward nie wraca na IP).
 * Problemy → incydenty (zrodlo=ptr_check).
 */
class Serwis
{
    public const ZRODLO = 'ptr_check';

    private const MIN_ODSTEP_S = 21600; // 6 h
    private const MAX_BACKOFF_S = 86400;

    private BaseConnection $db;
    private IncydentZapis $zapis;
    private AsMatcher $asMatcher;
    private CidrMatcher $cidrMatcher;
    private PtrResolver $ptrResolver;

    /** @var callable(): int */
    private $zegar;

    /** @var callable(): list<string> */
    private $zbierzIp;

    /** @var callable(string): string */
    private $ptrLookup;

    /** @var callable(string): string */
    private $forwardLookup;

    /** Przebieg pyta DNS równolegle (gdy nie wstrzyknięto własnych lookupów). */
    private bool $rownolegle;

    /**
     * @param (callable(): list<string>)|null   $zbierzIp
     * @param (callable(string): string)|null   $ptrLookup     zwraca PTR albo '' gdy brak; może rzucić BladDns (resolver nie odpowiedział)
     * @param (callable(string): string)|null   $forwardLookup zwraca IP albo '' gdy brak
     */
    public function __construct(
        ?BaseConnection $db = null,
        ?IncydentZapis $zapis = null,
        ?AsMatcher $asMatcher = null,
        ?PtrResolver $ptrResolver = null,
        ?callable $zegar = null,
        ?callable $zbierzIp = null,
        ?callable $ptrLookup = null,
        ?callable $forwardLookup = null,
    ) {
        $this->db           = $db ?? Database::connect();
        $this->zapis        = $zapis ?? new IncydentZapis($this->db);
        $this->asMatcher    = $asMatcher ?? new AsMatcher();
        $this->cidrMatcher  = new CidrMatcher();
        $this->ptrResolver  = $ptrResolver ?? new PtrResolver();
        $this->zegar        = $zegar ?? static fn (): int => time();
        $this->zbierzIp     = $zbierzIp ?? fn (): array => $this->ipZKlientow();
        $this->rownolegle   = $ptrLookup === null && $forwardLookup === null;
        $this->ptrLookup    = $ptrLookup ?? function (string $ip): string {
            $wynik = $this->ptrResolver->zapytaj($ip);
            if ($wynik['stan'] === 'blad') {
                throw new BladDns('ptr_check: resolver DNS nie odpowiedział dla ' . $ip);
            }

            return $wynik['stan'] === 'ok' ? (string) $wynik['nazwa'] : '';
        };
        $this->forwardLookup = $forwardLookup ?? fn (string $ptr): string => $this->ptrResolver->adresyWiele([$ptr])['adresy'][$ptr];
    }

    /**
     * @return array{status: string, msg: string, sprawdzone?: int, problemy?: int, incydenty?: int}
     */
    public function uruchom(): array
    {
        $teraz = ($this->zegar)();
        $stan  = $this->stan();

        $nastepne = self::ts($stan['nastepne_po'] ?? null);
        $proba    = self::ts($stan['ostatnia_proba_at'] ?? null);
        if ($proba !== null && $teraz - $proba < self::MIN_ODSTEP_S) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, raz na 6 h)'];
        }
        if ($nastepne !== null && $teraz < $nastepne) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (backoff po błędzie)'];
        }

        $this->zapiszStan(['ostatnia_proba_at' => self::fmt($teraz)]);

        $zapisanoWyniki = false;
        try {
            $ips = array_values(array_filter(array_map('trim', ($this->zbierzIp)())));
            if ($ips === []) {
                throw new \RuntimeException('ptr_check: brak adresów IP klientów (mcs_enrichment_lms puste?)');
            }

            $problemy   = 0;
            $wiersze    = [];
            $brzegowe   = [];
            $doSpr      = [];
            $odpytane   = 0;
            $bledyDns   = 0;
            $przerwano  = false;
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    continue;
                }
                // Adres sieci/broadcast nie ma mieć PTR — pomijamy i czyścimy stare alarmy.
                if ($this->czyBrzegowy($ip)) {
                    $brzegowe[] = $ip;
                    continue;
                }
                $doSpr[] = $ip;
            }
            $ptrLookup     = $this->ptrLookup;
            $forwardLookup = $this->forwardLookup;
            if ($this->rownolegle) {
                [$ptrLookup, $forwardLookup, $przerwano] = $this->odpytajRownolegle($doSpr);
            }
            foreach ($doSpr as $ip) {
                $odpytane++;
                try {
                    $wiersze[] = $this->sprawdzIp($ip, $teraz, $ptrLookup, $forwardLookup);
                } catch (BladDns) {
                    // Resolver nie odpowiedział dla tego IP — pomijamy je: bez wiersza,
                    // bez incydentu, poprzedni stan w mcs_ptr_ip zostaje nietknięty.
                    $bledyDns++;
                }
            }
            $wyczyszczono = $this->wyczyscBrzegowe($brzegowe);
            foreach ($wiersze as $w) {
                if ($w['status'] === 'brak_ptr' || $w['status'] === 'mismatch') {
                    $problemy++;
                }
            }
            // bez_forward (PTR bez A) liczy się tylko w statystyce, bez incydentu.

            $incydenty = $this->zapiszIp($teraz, $wiersze);
            $zapisanoWyniki = $wiersze !== [] || $brzegowe !== [];

            if ($przerwano) {
                throw new \RuntimeException(sprintf('ptr_check: resolver DNS nie odpowiada — przebieg przerwany (bez odpowiedzi %d z %d)', $bledyDns, $odpytane));
            }
            if ($odpytane > 0 && $bledyDns * 2 > $odpytane) {
                // Większość zapytań DNS się nie udała — wynik byłby niemiarodajny.
                // Poprawne wyniki są już zapisane; wyjątek uruchamia ścieżkę błędu (status blad, backoff).
                throw new \RuntimeException(sprintf('ptr_check: resolver DNS nie odpowiada (błędy %d z %d)', $bledyDns, $odpytane));
            }

            $msg = sprintf(
                'PTR %s: sprawdzone=%d, problemy=%d (brak PTR / mismatch), incydenty=%d, pominiete_brzegowe=%d (wyczyszczone=%d), błędy DNS=%d',
                $problemy > 0 ? 'PROBLEM' : 'OK',
                count($wiersze),
                $problemy,
                $incydenty,
                count($brzegowe),
                $wyczyszczono,
                $bledyDns,
            );

            $this->zapiszStan([
                'ostatnie_ok_at' => self::fmt($teraz),
                'nastepne_po'    => self::fmt($teraz + self::MIN_ODSTEP_S),
                'bledy_z_rzedu'  => 0,
                'wynik'          => $problemy > 0 ? 'trafienie' : 'czysto',
                'wynik_at'       => self::fmt($teraz),
                'problemy'       => $problemy,
                'sprawdzone'     => count($wiersze),
            ]);
            $this->historia($teraz, 'ok', count($wiersze), $problemy, null);

            return ['status' => 'ok', 'msg' => $msg, 'sprawdzone' => count($wiersze), 'problemy' => $problemy, 'incydenty' => $incydenty];
        } catch (\Throwable $e) {
            $bladUi = BladUi::komunikat($e, 'ptr_check pobieranie');
            $bledy  = (int) ($stan['bledy_z_rzedu'] ?? 0) + 1;
            $po     = $teraz + min(self::MAX_BACKOFF_S, self::MIN_ODSTEP_S * (2 ** min(10, $bledy - 1)));
            $this->zapiszStan([
                'bledy_z_rzedu'   => $bledy,
                'ostatni_blad'    => mb_substr($bladUi, 0, 1000),
                'ostatni_blad_at' => self::fmt($teraz),
                'nastepne_po'     => self::fmt($po),
            ]);
            $this->historia($teraz, 'blad', null, null, $bladUi);

            // Dopisek „wynik bez zmian” tylko gdy nic nie zapisano (przy częściowym zapisie przed błędem — nie).
            $dopisek = $zapisanoWyniki ? '' : ' — wynik bez zmian';

            return ['status' => 'blad', 'msg' => $bladUi . $dopisek . ', ponowna próba po ' . gmdate('Y-m-d H:i', $po) . ' UTC'];
        }
    }

    /**
     * Najpierw wszystkie PTR, potem forward dla znalezionych nazw. Zwraca lookupy czytające
     * z pobranych odpowiedzi oraz informację, czy resolver przestał odpowiadać.
     *
     * @param list<string> $ips
     *
     * @return array{0: callable(string): string, 1: callable(string): string, 2: bool}
     */
    private function odpytajRownolegle(array $ips): array
    {
        $ptr   = $this->ptrResolver->zapytajWiele($ips);
        $nazwy = [];
        if (! $ptr['przerwano']) {
            foreach ($ptr['wyniki'] as $ip => $w) {
                $nazwa = trim((string) $w['nazwa']);
                if ($w['stan'] === 'ok' && $nazwa !== $ip) {
                    $nazwy[$nazwa] = $nazwa;
                }
            }
        }
        $forward   = $this->ptrResolver->adresyWiele(array_values($nazwy));
        $przerwano = $ptr['przerwano'] || $forward['przerwano'];

        return [
            static function (string $ip) use ($ptr): string {
                $w = $ptr['wyniki'][$ip];
                if ($w['stan'] === 'blad') {
                    throw new BladDns('ptr_check: resolver DNS nie odpowiedział dla ' . $ip);
                }

                return $w['stan'] === 'ok' ? (string) $w['nazwa'] : '';
            },
            // W przerwanym przebiegu brak odpowiedzi nie może udawać „bez forward” (zamyka incydenty).
            static function (string $nazwa) use ($forward, $przerwano): string {
                if ($przerwano && (! isset($forward['adresy'][$nazwa]) || isset($forward['bezOdpowiedzi'][$nazwa]))) {
                    throw new BladDns('ptr_check: brak odpowiedzi forward dla ' . $nazwa);
                }

                return $forward['adresy'][$nazwa];
            },
            $przerwano,
        ];
    }

    /**
     * Sprawdzenie jednego IP: PTR + forward. Zwraca wiersz do zapisu.
     *
     * @return array{ip: string, ptr: ?string, forward_ip: ?string, status: string, problem_opis: string, waga: string, kategoria: string, sprawdzone_at: string}
     */
    public function sprawdzIp(string $ip, int $teraz, ?callable $ptrLookup = null, ?callable $forwardLookup = null): array
    {
        $ptr = trim(($ptrLookup ?? $this->ptrLookup)($ip));
        if ($ptr === '' || $ptr === $ip) {
            return [
                'ip' => $ip, 'ptr' => null, 'forward_ip' => null,
                'status' => 'brak_ptr', 'problem_opis' => 'brak rekordu PTR',
                'waga' => 'medium', 'kategoria' => 'dns', 'sprawdzone_at' => self::fmt($teraz),
            ];
        }
        $forward = trim(($forwardLookup ?? $this->forwardLookup)($ptr));
        if ($forward === '' || ! filter_var($forward, FILTER_VALIDATE_IP)) {
            // PTR wskazuje na nazwę bez rekordu A — typowy stan u małego ISP, nie incydent.
            return [
                'ip' => $ip, 'ptr' => $ptr, 'forward_ip' => null,
                'status' => 'bez_forward', 'problem_opis' => 'PTR ' . $ptr . ' nie ma rekordu A (forward pusty)',
                'waga' => '', 'kategoria' => '', 'sprawdzone_at' => self::fmt($teraz),
            ];
        }
        if (strcasecmp($forward, $ip) !== 0) {
            return [
                'ip' => $ip, 'ptr' => $ptr, 'forward_ip' => $forward,
                'status' => 'mismatch', 'problem_opis' => 'PTR ' . $ptr . ' wraca na ' . $forward . ', nie na ' . $ip,
                'waga' => 'high', 'kategoria' => 'dns', 'sprawdzone_at' => self::fmt($teraz),
            ];
        }

        return [
            'ip' => $ip, 'ptr' => $ptr, 'forward_ip' => $forward,
            'status' => 'ok', 'problem_opis' => '',
            'waga' => '', 'kategoria' => '', 'sprawdzone_at' => self::fmt($teraz),
        ];
    }

    /**
     * Odświeżenie pojedynczego IP na żądanie (przycisk „odśwież” w /dashboard/ptr):
     * sprawdza teraz i od razu zapisuje wiersz + ewentualny incydent. Zwraca wiersz wyniku.
     *
     * @return array{ip: string, ptr: ?string, forward_ip: ?string, status: string, problem_opis: string, waga: string, kategoria: string, sprawdzone_at: string}
     */
    public function odswiezJeden(string $ip): array
    {
        $ip    = trim($ip);
        $teraz = ($this->zegar)();
        if ($this->czyBrzegowy($ip)) {
            $wiersz = [
                'ip' => $ip, 'ptr' => null, 'forward_ip' => null,
                'status' => 'pominiety', 'problem_opis' => 'adres sieci/broadcast — pominięty',
                'waga' => '', 'kategoria' => '', 'sprawdzone_at' => self::fmt($teraz),
            ];
            $this->zapiszIp($teraz, [$wiersz]);
            $this->wyczyscBrzegowe([$ip]);

            return $wiersz;
        }
        $wiersz = $this->sprawdzIp($ip, $teraz);
        $this->zapiszIp($teraz, [$wiersz]);

        return $wiersz;
    }

    /**
     * Czy IP to adres sieci lub broadcast któregoś z zakresów
     * (prefixy własnego AS + mcs.siecSkan.cidry).
     */
    private function czyBrzegowy(string $ip): bool
    {
        $cidry = array_values(array_unique(array_merge(
            $this->asMatcher->cidryIpv4(),
            \McsPluginy\siec_skan\Serwis::zakresyDoSkanu(OpcjeMcs::tekst('mcs.siecSkan.cidry'), $this->asMatcher->cidryIpv4()),
        )));

        return $this->cidrMatcher->czyAdresBrzegowy($ip, $cidry)
            || $this->cidrMatcher->czyBrzegowy24Wewnatrz($ip, $cidry);
    }

    /**
     * Oznacza wiersze mcs_ptr_ip dla adresów brzegowych jako „pominiety”
     * i ukrywa ich incydenty ptr_check w UI. Zwraca liczbę ukrytych incydentów.
     *
     * @param list<string> $ips
     */
    private function wyczyscBrzegowe(array $ips): int
    {
        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            return 0;
        }

        foreach (array_chunk($ips, 500) as $paczka) {
            $this->db->table('mcs_ptr_ip')
                ->whereIn('ip', $paczka)
                ->update([
                    'status'        => 'pominiety',
                    'problem_opis'  => 'adres sieci/broadcast — pominięty',
                    'sprawdzone_at' => self::fmt(($this->zegar)()),
                ]);
        }

        $ukryte = 0;
        foreach (array_chunk($ips, 500) as $paczka) {
            $ukryte += $this->db->table('mcs_incydenty')
                ->where('zrodlo', self::ZRODLO)
                ->whereIn('podmiot', $paczka)
                ->where('ukryty_w_ui', false)
                ->update(['ukryty_w_ui' => true]);
        }

        return $ukryte;
    }

    /**
     * Ukrywa widoczne incydenty ptr_check dla IP, które nie mają już problemu
     * (status ok/bez_forward/pominiety) i czyści ich incydent_id w mcs_ptr_ip.
     *
     * @param list<string> $ips
     */
    private function ukryjStareIncydenty(array $ips): int
    {
        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            return 0;
        }

        $ukryte = 0;
        foreach (array_chunk($ips, 500) as $paczka) {
            $this->db->table('mcs_ptr_ip')
                ->whereIn('ip', $paczka)
                ->where('incydent_id IS NOT NULL')
                ->update(['incydent_id' => null]);
            $ukryte += $this->db->table('mcs_incydenty')
                ->where('zrodlo', self::ZRODLO)
                ->whereIn('podmiot', $paczka)
                ->where('ukryty_w_ui', false)
                ->update(['ukryty_w_ui' => true]);
        }

        return $ukryte;
    }

    /**
     * Upsert per IP + incydenty dla problemów. Zwraca liczbę nowych incydentów.
     *
     * @param list<array<string, mixed>> $wiersze
     */
    private function zapiszIp(int $teraz, array $wiersze): int
    {
        $daneIncydenty = [];
        $doUkrycia = [];
        $doOdkrycia = []; // indeksy w $daneIncydenty: nawrót problemu po naprawie — incydent ma wrócić do UI
        foreach ($wiersze as $w) {
            $istnieje = $this->db->table('mcs_ptr_ip')->where('ip', $w['ip'])->get()->getRowArray();
            $dane = [
                'ptr'           => $w['ptr'],
                'forward_ip'    => $w['forward_ip'],
                'status'        => $w['status'],
                'problem_opis'  => $w['problem_opis'],
                'sprawdzone_at' => $w['sprawdzone_at'],
            ];
            if ($istnieje === null) {
                $this->db->table('mcs_ptr_ip')->insert($dane + ['ip' => $w['ip']]);
            } else {
                $this->db->table('mcs_ptr_ip')->where('id', (int) $istnieje['id'])->update($dane);
            }
            if ($w['status'] === 'brak_ptr' || $w['status'] === 'mismatch') {
                // Problem nowy względem poprzedniego sprawdzenia (nawrót po naprawie albo zmiana
                // brak_ptr <-> mismatch): incydent z tym samym kluczem dedup mógł zostać ukryty
                // przy naprawie, więc trzeba go odkryć. Ten sam status = problem trwa,
                // wtedy zostawiamy ukrycie (ręczne „Ukryj”).
                if ($istnieje !== null && $istnieje['status'] !== $w['status']) {
                    $doOdkrycia[] = count($daneIncydenty);
                }
                $daneIncydenty[] = [
                    'zrodlo'           => self::ZRODLO,
                    'klucz_dedupu'     => self::ZRODLO . '|' . $w['ip'] . '|' . $w['status'],
                    'podmiot_typ'      => 'ip',
                    'podmiot'          => $w['ip'],
                    'zaobserwowano_at' => self::fmt($teraz),
                    'waga'             => $w['waga'],
                    'wersja_wagi'      => 'v1',
                    'kategoria'        => $w['kategoria'],
                    'tytul'            => mb_substr('PTR ' . $w['status'] . ': ' . $w['ip'] . ($w['problem_opis'] !== '' ? ' — ' . $w['problem_opis'] : ''), 0, 255),
                    'payload'          => ['ip' => $w['ip'], 'ptr' => $w['ptr'], 'forward_ip' => $w['forward_ip'], 'status' => $w['status']],
                ];
            } else {
                // Status wrócił do ok/bez_forward/pominiety — stary incydent ptr_check dla tego IP jest nieaktualny.
                $doUkrycia[] = $w['ip'];
            }
        }

        $this->ukryjStareIncydenty($doUkrycia);

        if ($daneIncydenty === []) {
            return 0;
        }

        $wyniki = $this->zapis->zapiszWiele($daneIncydenty);

        if ($doOdkrycia !== []) {
            $ids = [];
            foreach ($doOdkrycia as $i) {
                $ids[] = (int) $wyniki[$i]['incydent_id'];
            }
            foreach (array_chunk($ids, 500) as $paczka) {
                $this->db->table('mcs_incydenty')->whereIn('id', $paczka)->update(['ukryty_w_ui' => false]);
            }
        }

        $mapa = [];
        $i    = 0;
        foreach ($wiersze as $w) {
            if ($w['status'] !== 'brak_ptr' && $w['status'] !== 'mismatch') {
                continue;
            }
            $wiersz = $this->db->table('mcs_ptr_ip')->where('ip', $w['ip'])->get()->getRowArray();
            if (is_array($wiersz)) {
                $mapa[(int) $wiersz['id']] = $wyniki[$i]['incydent_id'];
            }
            $i++;
        }
        foreach (array_chunk($mapa, 500, true) as $paczka) {
            ZapisBatch::updateCaseWhereIn($this->db, 'mcs_ptr_ip', 'incydent_id', 'id', $paczka);
        }

        return count($wyniki);
    }

    /**
     * Własne adresy IP klientów (IPv4) z enrichmentu LMS, opcjonalnie tylko własne AS.
     *
     * @return list<string>
     */
    private function ipZKlientow(): array
    {
        $rows = $this->db->table('mcs_enrichment_lms')->select('ip')->get()->getResultArray();
        $out  = [];
        foreach ($rows as $row) {
            $ip = trim((string) ($row['ip'] ?? ''));
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                continue;
            }
            if ($this->asMatcher->jestWlaczone() && ! $this->asMatcher->czyNaszeIp($ip)) {
                continue;
            }
            $out[$ip] = $ip;
        }

        return array_values($out);
    }

    /** @return array<string, mixed> */
    public function stan(): array
    {
        $w = $this->db->table('mcs_ptr_stan')->where('id', 1)->get()->getRowArray();

        return is_array($w) ? $w : [];
    }

    /** @param array<string, mixed> $dane */
    private function zapiszStan(array $dane): void
    {
        $this->db->table('mcs_ptr_stan')->where('id', 1)->update($dane);
    }

    private function historia(int $teraz, string $status, ?int $sprawdzone, ?int $problemy, ?string $blad): void
    {
        $this->db->table('mcs_ptr_historia')->insert([
            'started_at' => self::fmt($teraz),
            'zakonczono' => self::fmt($teraz),
            'status'     => $status,
            'sprawdzone' => $sprawdzone ?? 0,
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
