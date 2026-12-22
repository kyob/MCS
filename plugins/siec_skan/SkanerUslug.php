<?php

namespace McsPluginy\siec_skan;

/**
 * Probes narażonych usług na pojedynczym IP (read-only, bez wysyłki danych):
 * - open_resolver  udp/53  — rekurencyjny DNS A example.com, odpowiedź z RA+AN
 * - open_relay     tcp/25  — EHLO + MAIL FROM + RCPT TO do domeny testowej (bez DATA)
 * - ntp_monlist    udp/123 — pakiet NTP mode 7 (monlist)
 * - snmp_public    udp/161 — SNMPv2c GET sysDescr community „public”
 * - redis_noauth   tcp/6379 — PING bez AUTH
 * - memcached      tcp/11211 — version
 *
 * Transport wstrzykiwany jako callable dla testów.
 */
final class SkanerUslug
{
    /** Liczba IP skanowanych równolegle w jednej grupie (× 6 usług = do 192 gniazd). */
    public const ROWNOLEGLE_IP = 32;

    /** @var array<string, array{proto: string, port: int}> */
    public const USLUGI = [
        'open_resolver' => ['proto' => 'udp', 'port' => 53],
        'open_relay'    => ['proto' => 'tcp', 'port' => 25],
        'ntp_monlist'   => ['proto' => 'udp', 'port' => 123],
        'snmp_public'   => ['proto' => 'udp', 'port' => 161],
        'redis_noauth'  => ['proto' => 'tcp', 'port' => 6379],
        'memcached'     => ['proto' => 'tcp', 'port' => 11211],
    ];

    /** @var callable(string $proto, string $ip, int $port, string $payload, float $timeout): ?string */
    private $transport;

    /** @var callable(string $ip, int $port, float $timeout): ?string zwraca opis wykrycia albo null */
    private $relayProbe;
    private float $timeout;

    /** true, gdy transport wstrzyknięto w konstruktorze (testy) — skanujWiele idzie wtedy po kolei */
    private bool $wlasnyTransport;

    /**
     * @param null|callable(string, string, int, string, float): ?string $transport
     * @param null|callable(string, int, float): ?string                $relayProbe sesja SMTP na jednym gnieździe
     */
    public function __construct(?callable $transport = null, ?callable $relayProbe = null, float $timeout = 1.0)
    {
        $this->wlasnyTransport = $transport !== null;
        $this->transport  = $transport ?? [self::class, 'transportDomyslny'];
        $this->relayProbe = $relayProbe ?? [self::class, 'relayDomyslny'];
        $this->timeout    = max(0.2, $timeout);
    }

    /**
     * Skan jednego IP. Zwraca tylko wykryte usługi.
     *
     * @return array<string, array{otwarta: bool, szczegoly: string}>
     */
    public function skanujIp(string $ip): array
    {
        $out = [];
        foreach (self::USLUGI as $usluga => $cfg) {
            $wynik = $this->probe($usluga, $ip, $cfg['proto'], (int) $cfg['port']);
            if ($wynik !== null) {
                $out[$usluga] = ['otwarta' => true, 'szczegoly' => $wynik];
            }
        }

        return $out;
    }

    /**
     * Skan wielu IP. Domyślnie równolegle (grupy po ROWNOLEGLE_IP, nieblokujące gniazda
     * i stream_select); przy wstrzykniętym transporcie (testy) po kolei przez skanujIp.
     *
     * @param list<string> $ips
     *
     * @return array<string, array<string, array{otwarta: bool, szczegoly: string}>> ip => wynik jak ze skanujIp, tylko IP z wykryciem
     */
    public function skanujWiele(array $ips): array
    {
        $out = [];
        if ($this->wlasnyTransport) {
            foreach ($ips as $ip) {
                $w = $this->skanujIp($ip);
                if ($w !== []) {
                    $out[$ip] = $w;
                }
            }

            return $out;
        }
        foreach (array_chunk(array_values($ips), self::ROWNOLEGLE_IP) as $grupa) {
            foreach ($this->skanujGrupe($grupa) as $ip => $w) {
                $out[$ip] = $w;
            }
        }

        return $out;
    }

    /**
     * Jedna grupa IP na nieblokujących gniazdach. Twardy limit czasu grupy:
     * $this->timeout na połączenie (faza 1) i $this->timeout na odpowiedź (faza 2).
     * open_relay: równolegle tylko connect na tcp/25; sesja SMTP (relayProbe) po kolei
     * dla IP z otwartym portem. Odmowa połączenia lub ICMP = brak wykrycia, nie wyjątek.
     *
     * @param list<string> $ips
     *
     * @return array<string, array<string, array{otwarta: bool, szczegoly: string}>>
     */
    private function skanujGrupe(array $ips): array
    {
        /** @var list<array{ip: string, usluga: string, sock: resource, stan: string}> */
        $gniazdka = [];
        /** @var array<int, int> (int) gniazda => indeks w $gniazdka (stream_select nie gwarantuje kluczy) */
        $idGniazda = [];
        $relay25   = []; // ip => true dla otwartego tcp/25
        $wyniki    = []; // ip => [usluga => szczegoly]

        $dodaj = static function (string $ip, string $usluga, $sock, string $stan) use (&$gniazdka, &$idGniazda): void {
            $gniazdka[]             = ['ip' => $ip, 'usluga' => $usluga, 'sock' => $sock, 'stan' => $stan];
            $idGniazda[(int) $sock] = array_key_last($gniazdka);
        };
        $usun = static function (int $i) use (&$gniazdka, &$idGniazda): void {
            unset($idGniazda[(int) $gniazdka[$i]['sock']], $gniazdka[$i]);
        };

        try {
            foreach ($ips as $ip) {
                foreach (self::USLUGI as $usluga => $cfg) {
                    $proto = $cfg['proto'];
                    $port  = (int) $cfg['port'];
                    if ($proto === 'udp') {
                        // UDP „connect” nie robi I/O — payload od razu, potem czekamy na odpowiedź
                        $sock = @stream_socket_client("udp://{$ip}:{$port}", $errno, $errstr, $this->timeout);
                        if ($sock === false) {
                            continue;
                        }
                        stream_set_blocking($sock, false);
                        @fwrite($sock, (string) $this->payloadDlaUslugi($usluga));
                        $dodaj($ip, $usluga, $sock, 'recv');
                        continue;
                    }
                    $sock = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, 0, STREAM_CLIENT_ASYNC_CONNECT);
                    if ($sock === false) {
                        continue;
                    }
                    stream_set_blocking($sock, false);
                    $dodaj($ip, $usluga, $sock, 'connect');
                }
            }

            // Faza 1: dokończenie połączeń TCP (limit $this->timeout od startu grupy).
            $deadline = microtime(true) + $this->timeout;
            while (true) {
                $write = [];
                foreach ($gniazdka as $i => $g) {
                    if ($g['stan'] === 'connect') {
                        $write[] = $g['sock'];
                    }
                }
                if ($write === []) {
                    break;
                }
                $pozostalo = $deadline - microtime(true);
                if ($pozostalo <= 0) {
                    break;
                }
                $read   = null;
                $except = null;
                $n = @stream_select($read, $write, $except, (int) $pozostalo, (int) (($pozostalo - (int) $pozostalo) * 1_000_000));
                if ($n === false || $n === 0) {
                    break;
                }
                foreach ($write as $sock) {
                    $i = $idGniazda[(int) $sock];
                    $g = $gniazdka[$i];
                    if (@stream_socket_get_name($sock, true) !== false) {
                        if ($g['usluga'] === 'open_relay') {
                            $relay25[$g['ip']] = true;
                            fclose($sock);
                            $usun($i);
                            continue;
                        }
                        @fwrite($sock, (string) $this->payloadDlaUslugi($g['usluga']));
                        $gniazdka[$i]['stan'] = 'recv';
                        continue;
                    }
                    // odmowa połączenia / ICMP — brak wykrycia
                    fclose($sock);
                    $usun($i);
                }
            }

            // Faza 2: odpowiedzi (limit $this->timeout od końca fazy 1).
            $deadline = microtime(true) + $this->timeout;
            while (true) {
                $read = [];
                foreach ($gniazdka as $i => $g) {
                    if ($g['stan'] === 'recv') {
                        $read[] = $g['sock'];
                    }
                }
                if ($read === []) {
                    break;
                }
                $pozostalo = $deadline - microtime(true);
                if ($pozostalo <= 0) {
                    break;
                }
                $write  = null;
                $except = null;
                $n = @stream_select($read, $write, $except, (int) $pozostalo, (int) (($pozostalo - (int) $pozostalo) * 1_000_000));
                if ($n === false || $n === 0) {
                    break;
                }
                foreach ($read as $sock) {
                    $i    = $idGniazda[(int) $sock];
                    $g    = $gniazdka[$i];
                    $resp = @fread($sock, 4096);
                    $szczegoly = $this->ocen($g['usluga'], is_string($resp) && $resp !== '' ? $resp : null);
                    if ($szczegoly !== null) {
                        $wyniki[$g['ip']][$g['usluga']] = $szczegoly;
                    }
                    fclose($sock);
                    $usun($i);
                }
            }
        } finally {
            foreach ($gniazdka as $g) {
                fclose($g['sock']);
            }
        }

        // open_relay: pełna sesja SMTP po kolei, tylko dla IP z otwartym tcp/25.
        foreach (array_keys($relay25) as $ip) {
            $w = ($this->relayProbe)($ip, 25, $this->timeout);
            if ($w !== null) {
                $wyniki[$ip]['open_relay'] = $w;
            }
        }

        $out = [];
        foreach ($wyniki as $ip => $uslugi) {
            foreach ($uslugi as $usluga => $szczegoly) {
                $out[$ip][$usluga] = ['otwarta' => true, 'szczegoly' => $szczegoly];
            }
        }

        return $out;
    }

    /**
     * @return ?string szczegóły wykrycia albo null gdy usługa zamknięta/niemrawa
     */
    private function probe(string $usluga, string $ip, string $proto, int $port): ?string
    {
        if ($usluga === 'open_relay') {
            return ($this->relayProbe)($ip, $port, $this->timeout);
        }
        $payload = $this->payloadDlaUslugi($usluga);
        if ($payload === null) {
            return null;
        }
        $resp = ($this->transport)($proto, $ip, $port, $payload, $this->timeout);

        return $this->ocen($usluga, $resp);
    }

    /**
     * Payload probe dla usługi (null dla open_relay — tam sesja SMTP w relayProbe).
     */
    private function payloadDlaUslugi(string $usluga): ?string
    {
        switch ($usluga) {
            case 'open_resolver':
                return self::pakietDnsRekurencyjny('example.com');
            case 'ntp_monlist':
                return self::pakietMonlist();
            case 'snmp_public':
                return self::pakietSnmpPublic();
            case 'redis_noauth':
                return "PING\r\n";
            case 'memcached':
                return "version\r\n";
        }

        return null;
    }

    /**
     * Ocena odpowiedzi tą samą logiką co probe(): opis wykrycia albo null.
     */
    private function ocen(string $usluga, ?string $resp): ?string
    {
        switch ($usluga) {
            case 'open_resolver':
                return self::czyOpenResolver($resp) ? 'odpowiada rekurencyjnie (RA, A example.com)' : null;
            case 'ntp_monlist':
                return self::czyMonlist($resp) ? 'odpowiedź monlist (mode 7)' : null;
            case 'snmp_public':
                return self::czySnmpPublic($resp) ? 'SNMP community „public” odpowiada' : null;
            case 'redis_noauth':
                return is_string($resp) && str_starts_with($resp, '+PONG') ? 'PONG bez AUTH' : null;
            case 'memcached':
                return is_string($resp) && str_starts_with($resp, 'VERSION ') ? trim($resp) : null;
        }

        return null;
    }

    /**
     * Sesja SMTP na jednym gnieździe: banner 220 → EHLO → MAIL FROM → RCPT TO do domeny
     * testowej (bez DATA — read-only). Zwraca opis wykrycia albo null.
     */
    public static function relayDomyslny(string $ip, int $port, float $timeout): ?string
    {
        $sock = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, $timeout);
        if ($sock === false) {
            return null;
        }
        stream_set_timeout($sock, (int) $timeout, (int) (($timeout - (int) $timeout) * 1_000_000));
        $czytaj = static function ($s) use ($timeout): ?string {
            $resp = @fread($s, 4096);

            return is_string($resp) && $resp !== '' ? $resp : null;
        };
        $banner = $czytaj($sock);
        if ($banner === null || ! str_starts_with($banner, '220')) {
            fclose($sock);

            return null;
        }
        foreach (["EHLO skan.mcs.local\r\n", "MAIL FROM:<skan@mcs.local>\r\n", "RCPT TO:<probe@invalid.example>\r\n"] as $cmd) {
            @fwrite($sock, $cmd);
            $resp = $czytaj($sock);
            if ($resp === null) {
                fclose($sock);

                return null;
            }
            $kod = substr($resp, 0, 3);
            $dozwolone = $cmd === "EHLO skan.mcs.local\r\n" || str_starts_with($cmd, 'MAIL') ? '250' : null;
            if ($cmd === "RCPT TO:<probe@invalid.example>\r\n") {
                fclose($sock);
                if ($kod === '250' || $kod === '251') {
                    return 'RCPT do domeny obcej zaakceptowany: ' . trim($resp);
                }

                return null;
            }
            if ($kod !== $dozwolone) {
                fclose($sock);

                return null;
            }
        }
        fclose($sock);

        return null;
    }

    /**
     * @param ?string $resp hamowana odpowiedź DNS
     */
    public static function czyOpenResolver(?string $resp): bool
    {
        if (! is_string($resp) || strlen($resp) < 12) {
            return false;
        }
        $flags = unpack('n', substr($resp, 2, 2))[1];
        $ra    = ($flags & 0x0080) !== 0; // Recursion Available
        $an    = unpack('n', substr($resp, 6, 2))[1];

        return $ra && $an > 0;
    }

    /**
     * Odpowiedź SNMPv2c z community „public”: pakiet zaczyna się od 0x30, zawiera
     * community „public”, a zaraz po nim tag GetResponse 0xA2. Echo żądania
     * (GetRequest 0xA0) ani losowy bajt 0x00 w treści nie dają trafienia.
     */
    public static function czySnmpPublic(?string $resp): bool
    {
        if (! is_string($resp) || $resp === '' || $resp[0] !== "\x30") {
            return false;
        }
        $pos = strpos($resp, "\x04\x06public");
        if ($pos === false) {
            return false;
        }

        return substr($resp, $pos + 8, 1) === "\xa2";
    }

    /**
     * Odpowiedź NTP mode 7 na monlist: bit odpowiedzi 0x80 i tryb 7 w bajcie 0,
     * kod żądania 0x2a w bajcie 3, długość >= 8, kod błędu (górne 4 bity bajtu 4)
     * równy 0 i liczba elementów (dolne 12 bitów bajtów 4-5) > 0.
     * Echo żądania (bajt 0 bez bitu 0x80) nie daje trafienia.
     */
    public static function czyMonlist(?string $resp): bool
    {
        if (! is_string($resp) || strlen($resp) < 8) {
            return false;
        }
        $b0 = ord($resp[0]);
        if (($b0 & 0x07) !== 7 || ($b0 & 0x80) === 0) {
            return false;
        }
        if (ord($resp[3]) !== 0x2a) {
            return false;
        }
        $blad = ord($resp[4]) >> 4;
        $ile  = ((ord($resp[4]) & 0x0f) << 8) | ord($resp[5]);

        return $blad === 0 && $ile > 0;
    }

    private static function pakietDnsRekurencyjny(string $domena): string
    {
        $id = random_bytes(2);
        // flags: RD=1
        $header = $id . "\x01\x00" . pack('n', 1) . pack('n', 0) . pack('n', 0) . pack('n', 0);
        $qname  = '';
        foreach (explode('.', $domena) as $cz) {
            $qname .= chr(strlen($cz)) . $cz;
        }
        $qname .= "\x00";

        return $header . $qname . pack('n', 1) . pack('n', 1); // A, IN
    }

    private static function pakietMonlist(): string
    {
        // NTP mode 7 (private), VN=2, implementacja XNTPD=3, żądanie MON_GETLIST_1 (42) — 48 bajtów
        $p = "\x17\x00\x03\x2a";
        $p .= str_repeat("\x00", 44);

        return $p;
    }

    private static function pakietSnmpPublic(): string
    {
        // SNMPv2c GET sysDescr.0 (1.3.6.1.2.1.1.1.0), community "public"
        $oid     = "\x06\x08\x2b\x06\x01\x02\x01\x01\x01\x00";
        $varbind = "\x30" . self::berLen($oid . "\x05\x00"); // varbind: OID + null
        $pdu     = "\xa0" . self::berLen( // GetRequest
            "\x02\x01\x01" // request-id 1
            . "\x02\x01\x00" // error-status
            . "\x02\x01\x00" // error-index
            . "\x30" . self::berLen($varbind) // lista varbindów
        );
        $msg = "\x30" . self::berLen(
            "\x02\x01\x01" // version v2c
            . "\x04\x06public" // community
            . $pdu
        );

        return $msg;
    }

    /** Kodowanie BER długości: bajt(y) długości + treść. */
    private static function berLen(string $zawartosc): string
    {
        $len = strlen($zawartosc);
        if ($len < 128) {
            return chr($len) . $zawartosc;
        }
        $b = ltrim(pack('N', $len), "\x00");

        return chr(0x80 | strlen($b)) . $b . $zawartosc;
    }

    /**
     * Domyślny transport: TCP connect+write/read albo UDP send/recv z timeoutem.
     *
     * @return ?string odpowiedź (dla TCP bez payload = banner) albo null przy timeout/brak odpowiedzi
     */
    public static function transportDomyslny(string $proto, string $ip, int $port, string $payload, float $timeout): ?string
    {
        if ($proto === 'udp') {
            $sock = @stream_socket_client("udp://{$ip}:{$port}", $errno, $errstr, $timeout);
            if ($sock === false) {
                return null;
            }
            stream_set_timeout($sock, (int) $timeout, (int) (($timeout - (int) $timeout) * 1_000_000));
            @fwrite($sock, $payload);
            $resp = @fread($sock, 4096);
            fclose($sock);

            return is_string($resp) && $resp !== '' ? $resp : null;
        }

        $sock = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, $timeout);
        if ($sock === false) {
            return null;
        }
        stream_set_timeout($sock, (int) $timeout, (int) (($timeout - (int) $timeout) * 1_000_000));
        if ($payload !== '') {
            @fwrite($sock, $payload);
        }
        $resp = @fread($sock, 4096);
        fclose($sock);

        return is_string($resp) && $resp !== '' ? $resp : null;
    }
}
