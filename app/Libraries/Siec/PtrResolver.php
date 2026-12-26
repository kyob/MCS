<?php

namespace App\Libraries\Siec;

use App\Libraries\Dnsbl\DnsPakiet;
use App\Libraries\Dnsbl\DnsblNarzedzia;
use App\Libraries\Dnsbl\SilnikZapytan;
use App\Libraries\OpcjeMcs;

/**
 * Synchroniczny lookup PTR (RFC 1035, typ 12) po UDP z TWARDYM timeoutem
 * (stream_select) — zamiennik blokującego gethostbyaddr() w requestcie HTTP
 * (issue #447: zimny cache revDNS nie może wieszać workera php-fpm).
 *
 * Resolver: lokalny unbound (mcs.revDns.resolver, domyślnie 127.0.0.1) — jak skaner DNSBL,
 * nie systemowy resolv.conf. Timeout: mcs.revDns.timeoutMs (domyślnie 300 ms).
 * Timeout / NXDOMAIN / błąd / śmieciowy pakiet → null (fallback „bez PTR”).
 * zapytaj() rozróżnia te stany (ok / brak / blad) — potrzebne pluginowi ptr_check,
 * żeby nie zgłaszać „brak PTR” gdy resolver w ogóle nie odpowiedział.
 */
final class PtrResolver
{
    public const TYP_PTR = 12;

    private const W_LOCIE = 32;

    /** Tyle zapytań z rzędu bez żadnej odpowiedzi uruchamia kontrolę resolvera. */
    private const PROG_CISZY = 100;

    /** Forward rozwiązuje się rekurencyjnie, więc dostaje więcej czasu niż PTR z cache. */
    private const FORWARD_TIMEOUT_S = 2.0;

    private string $serwer;
    private int $port;
    private float $timeout;

    public function __construct(?string $serwer = null, ?int $port = null, ?float $timeoutMs = null)
    {
        $resolver = trim((string) ($serwer ?? env('mcs.revDns.resolver', '127.0.0.1')));
        if (filter_var($resolver, FILTER_VALIDATE_IP) === false) {
            $resolver = '127.0.0.1';
        }
        $this->serwer  = $resolver;
        $this->port    = max(1, $port ?? 53);
        $ms            = $timeoutMs ?? OpcjeMcs::int('mcs.revDns.timeoutMs');
        $this->timeout = max(0.05, $ms / 1000);
    }

    /**
     * Hostname PTR albo null. Całość ograniczona twardym timeoutem — nigdy nie blokuje dłużej.
     * Zachowanie bez zmian (nazwa albo null); do rozróżnienia „brak PTR” od błędu
     * resolvera służy zapytaj().
     */
    public function lookup(string $ip): ?string
    {
        $wynik = $this->zapytaj($ip);

        return $wynik['stan'] === 'ok' ? $wynik['nazwa'] : null;
    }

    /**
     * Zapytanie PTR ze stanem odpowiedzi:
     * - ok   — jest rekord PTR (nazwa w 'nazwa'),
     * - brak — poprawna odpowiedź o zgodnym id: RCODE 0 bez PTR albo RCODE 3 (NXDOMAIN),
     * - blad — timeout, błąd gniazda, ICMP, inny RCODE (SERVFAIL, REFUSED…), uszkodzony
     *          lub niezgodny pakiet, nieprawidłowy IP, wyjątek.
     *
     * @return array{stan: 'ok'|'brak'|'blad', nazwa: ?string}
     */
    public function zapytaj(string $ip): array
    {
        $blad = ['stan' => 'blad', 'nazwa' => null];
        $ip   = trim($ip);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return $blad;
        }

        $socket = null;
        try {
            $nazwa = self::nazwaPtr($ip);
            $id    = random_int(0, 0xFFFF);
            $pak   = DnsPakiet::zapytanie($id, $nazwa, self::TYP_PTR);

            $err    = 0;
            $msg    = '';
            $socket = @stream_socket_client('udp://' . $this->serwer . ':' . $this->port, $err, $msg, $this->timeout);
            if ($socket === false) {
                return $blad;
            }
            stream_set_blocking($socket, false);
            if (@fwrite($socket, $pak) !== strlen($pak)) {
                return $blad;
            }

            $termin = microtime(true) + $this->timeout;
            while (true) {
                $pozostaje = $termin - microtime(true);
                if ($pozostaje <= 0.0) {
                    return $blad; // twardy timeout — dalej już nie czekamy
                }
                $czytaj = [$socket];
                $zapis  = null;
                $wyj    = null;
                $sek    = (int) floor($pozostaje);
                $usek   = (int) (($pozostaje - $sek) * 1_000_000);
                $n      = @stream_select($czytaj, $zapis, $wyj, $sek, $usek);
                if ($n === false || $n === 0) {
                    continue; // brak danych przed terminem — pętla sama dojdzie do timeoutu
                }
                $buf = @stream_socket_recvfrom($socket, 4096);
                if ($buf === false || $buf === '') {
                    return $blad; // ICMP/odmowa (np. port zamknięty) — nie czekamy do końca
                }

                return self::klasyfikujOdpowiedz($buf, $id);
            }
        } catch (\Throwable) {
            return $blad;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * Równoległe zapytaj() dla wielu IP — te same stany. 'przerwano' = resolver milczy,
     * reszta zapytań nie została wysłana do końca i ma stan 'blad'.
     *
     * @param list<string> $ips poprawne adresy IP
     *
     * @return array{wyniki: array<string, array{stan: 'ok'|'brak'|'blad', nazwa: ?string}>, przerwano: bool}
     */
    public function zapytajWiele(array $ips): array
    {
        $zadania = [];
        foreach ($ips as $ip) {
            $zadania[$ip] = ['klucz' => $ip, 'nazwa' => self::nazwaPtr($ip), 'typ' => self::TYP_PTR];
        }
        // Bez ponowień — jak zapytaj().
        [$odp, $przerwano] = $this->rownolegle($zadania, $this->timeout, 0);

        $wyniki = [];
        foreach ($ips as $ip) {
            $wynik = ['stan' => 'blad', 'nazwa' => null];
            $buf   = $odp[$ip]['pakiet'] ?? null;
            if ($buf !== null) {
                try {
                    $wynik = self::klasyfikujOdpowiedz($buf, (int) unpack('n', $buf)[1]);
                } catch (\Throwable) {
                    // uszkodzony pakiet = 'blad'
                }
            }
            $wyniki[$ip] = $wynik;
        }

        return ['wyniki' => $wyniki, 'przerwano' => $przerwano];
    }

    /**
     * Równoległy forward (rekord A) przez ten sam resolver. Jak gethostbyname(): pierwszy adres
     * albo '' (NXDOMAIN, SERVFAIL, brak odpowiedzi). Inaczej niż gethostbyname(): nie czyta
     * /etc/hosts ani search domain.
     *
     * @param list<string> $nazwy
     *
     * @return array{adresy: array<string, string>, bezOdpowiedzi: array<string, true>, przerwano: bool}
     */
    public function adresyWiele(array $nazwy): array
    {
        $zadania = [];
        foreach ($nazwy as $nazwa) {
            if (filter_var($nazwa, FILTER_VALIDATE_IP) === false) {
                $zadania[$nazwa] = ['klucz' => $nazwa, 'nazwa' => $nazwa, 'typ' => DnsPakiet::TYP_A];
            }
        }
        // Jedno ponowienie — zgubiony pakiet nie może udawać braku rekordu A.
        [$odp, $przerwano] = $this->rownolegle($zadania, max(self::FORWARD_TIMEOUT_S, $this->timeout), 1);

        $adresy = $bezOdpowiedzi = [];
        foreach ($nazwy as $nazwa) {
            if (! isset($zadania[$nazwa])) {
                $adresy[$nazwa] = (string) $nazwa; // PTR będący adresem IP
                continue;
            }
            $w              = $odp[$nazwa] ?? null;
            $adresy[$nazwa] = ($w['rcode'] ?? null) === DnsPakiet::RCODE_NOERROR ? ($w['a'][0] ?? '') : '';
            if ($w === null || in_array($w['status'], ['timeout', 'blad', 'anulowane'], true)) {
                $bezOdpowiedzi[$nazwa] = true;
            }
        }

        return ['adresy' => $adresy, 'bezOdpowiedzi' => $bezOdpowiedzi, 'przerwano' => $przerwano];
    }

    /**
     * @param array<string, array{klucz: string, nazwa: string, typ: int}> $zadania
     *
     * @return array{0: array<string, array<string, mixed>>, 1: bool} odpowiedzi + czy przerwano
     */
    private function rownolegle(array $zadania, float $timeout, int $retry): array
    {
        if ($zadania === []) {
            return [[], false];
        }
        // Wiele grup, bo silnik w jednym obiegu wysyła po jednym zapytaniu na grupę.
        $lista = [];
        $i     = 0;
        foreach ($zadania as $z) {
            $lista[] = $z + ['grupa' => 'g' . ($i++ % self::W_LOCIE)];
        }
        $silnik    = new SilnikZapytan($this->serwer, $this->port, 1_000_000.0, self::W_LOCIE, $timeout, $retry);
        $cisza     = 0;
        $przerwano = false;
        $odp       = $silnik->wykonaj($lista, function (string $klucz, array $w) use ($silnik, &$cisza, &$przerwano): void {
            $cisza = $w['status'] === 'odp' ? 0 : $cisza + 1;
            if ($przerwano || $cisza < self::PROG_CISZY) {
                return;
            }
            // Milczeć może też sama jedna strefa — zanim przerwiemy, pytamy o adres lokalny.
            if ($this->zyje()) {
                $cisza = 0;

                return;
            }
            $przerwano = true;
            for ($g = 0; $g < self::W_LOCIE; $g++) {
                $silnik->anulujGrupe('g' . $g);
            }
        });

        return [$odp, $przerwano];
    }

    private function zyje(): bool
    {
        for ($i = 0; $i < 3; $i++) {
            if ($this->zapytaj('127.0.0.1')['stan'] !== 'blad') {
                return true;
            }
        }

        return false;
    }

    /**
     * Klasyfikacja odebranego pakietu DNS (bez sieci — czyste przetwarzanie bufora).
     * Ucięta nazwa rzuca wyjątek (łapie go zapytaj() → stan 'blad').
     *
     * @return array{stan: 'ok'|'brak'|'blad', nazwa: ?string}
     */
    private static function klasyfikujOdpowiedz(string $buf, int $oczekiwaneId): array
    {
        $blad = ['stan' => 'blad', 'nazwa' => null];
        if (strlen($buf) < 12) {
            return $blad;
        }
        $h = unpack('nid/nflagi/nqd/nan/nns/nar', substr($buf, 0, 12));
        if ($h === false || ($h['flagi'] & 0x8000) === 0 || $h['id'] !== $oczekiwaneId) {
            return $blad; // nie jest odpowiedzią albo należy do innego zapytania
        }
        $rcode = $h['flagi'] & 0x000F;
        if ($rcode === DnsPakiet::RCODE_NXDOMAIN) {
            return ['stan' => 'brak', 'nazwa' => null];
        }
        if ($rcode !== DnsPakiet::RCODE_NOERROR) {
            return $blad; // SERVFAIL / REFUSED / inne — resolver odpowiedział błędem, nie „brakiem PTR”
        }

        $dlugosc = strlen($buf);
        $off     = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            $off = self::pominNazwe($buf, $off) + 4;
            if ($off > $dlugosc) {
                return $blad;
            }
        }
        for ($i = 0; $i < $h['an']; $i++) {
            $off = self::pominNazwe($buf, $off);
            if ($off + 10 > $dlugosc) {
                return $blad;
            }
            $r = unpack('ntyp/nklasa/Nttl/ndl', substr($buf, $off, 10));
            if ($r === false) {
                return $blad;
            }
            $off += 10;
            if ($off + $r['dl'] > $dlugosc) {
                return $blad;
            }
            if ($r['typ'] === self::TYP_PTR) {
                [$nazwa] = self::czytajNazwe($buf, $off);

                return $nazwa === '' ? ['stan' => 'brak', 'nazwa' => null] : ['stan' => 'ok', 'nazwa' => $nazwa];
            }
            $off += $r['dl'];
        }

        return ['stan' => 'brak', 'nazwa' => null];
    }

    /**
     * Nazwa zapytania PTR: odwrócone oktety + in-addr.arpa (IPv4) albo nibble + ip6.arpa (IPv6).
     */
    public static function nazwaPtr(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return DnsblNarzedzia::odwrocOktety($ip) . '.in-addr.arpa';
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            throw new \InvalidArgumentException('To nie jest adres IP: ' . $ip);
        }
        $nibble = str_split(bin2hex($bin));

        return implode('.', array_reverse($nibble)) . '.ip6.arpa';
    }

    /**
     * Parsuje odpowiedź DNS; zwraca pierwszy rekord PTR albo null (NXDOMAIN / brak PTR / zły pakiet).
     * Public static (jak DnsPakiet::parsuj) — testowalne bez sieci.
     */
    public static function parsujPtr(string $buf, int $oczekiwaneId): ?string
    {
        if (strlen($buf) < 12) {
            return null;
        }
        $h = unpack('nid/nflagi/nqd/nan/nns/nar', substr($buf, 0, 12));
        if ($h === false || ($h['flagi'] & 0x8000) === 0 || $h['id'] !== $oczekiwaneId) {
            return null;
        }

        $off = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            $off = self::pominNazwe($buf, $off) + 4;
        }
        for ($i = 0; $i < $h['an']; $i++) {
            $off = self::pominNazwe($buf, $off);
            if ($off + 10 > strlen($buf)) {
                return null;
            }
            $r = unpack('ntyp/nklasa/Nttl/ndl', substr($buf, $off, 10));
            if ($r === false) {
                return null;
            }
            $off += 10;
            if ($off + $r['dl'] > strlen($buf)) {
                return null;
            }
            if ($r['typ'] === self::TYP_PTR) {
                [$nazwa] = self::czytajNazwe($buf, $off);

                return $nazwa === '' ? null : $nazwa;
            }
            $off += $r['dl'];
        }

        return null;
    }

    private static function pominNazwe(string $buf, int $off): int
    {
        $len = strlen($buf);
        while (true) {
            if ($off >= $len) {
                throw new \UnexpectedValueException('Ucięta nazwa DNS');
            }
            $dl = ord($buf[$off]);
            if ($dl === 0) {
                return $off + 1;
            }
            if (($dl & 0xC0) === 0xC0) {
                return $off + 2;
            }
            $off += $dl + 1;
        }
    }

    /**
     * Dekoduje nazwę DNS (z kompresją — wskaźniki 0xC0) spod offsetu.
     *
     * @return array{0: string, 1: int} nazwa bez końcowej kropki + offset tuż za nazwą w oryginale
     */
    private static function czytajNazwe(string $buf, int $off): array
    {
        $len      = strlen($buf);
        $etykiety = [];
        $koniec   = $off;
        $poSkoku  = false;
        $skoki    = 0;
        while (true) {
            if ($off >= $len || $skoki > 16) {
                throw new \UnexpectedValueException('Ucięta/pętlowa nazwa DNS');
            }
            $dl = ord($buf[$off]);
            if ($dl === 0) {
                if (! $poSkoku) {
                    $koniec = $off + 1;
                }
                break;
            }
            if (($dl & 0xC0) === 0xC0) {
                if ($off + 1 >= $len) {
                    throw new \UnexpectedValueException('Ucięty wskaźnik kompresji DNS');
                }
                if (! $poSkoku) {
                    $koniec = $off + 2;
                }
                $off = (($dl & 0x3F) << 8) | ord($buf[$off + 1]);
                $poSkoku = true;
                $skoki++;
                continue;
            }
            if ($off + 1 + $dl > $len) {
                throw new \UnexpectedValueException('Ucięta etykieta DNS');
            }
            $etykiety[] = substr($buf, $off + 1, $dl);
            $off       += $dl + 1;
        }

        return [implode('.', $etykiety), $koniec];
    }
}
