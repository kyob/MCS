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

    /**
     * @param null|callable(string, string, int, string, float): ?string $transport
     * @param null|callable(string, int, float): ?string                $relayProbe sesja SMTP na jednym gnieździe
     */
    public function __construct(?callable $transport = null, ?callable $relayProbe = null, float $timeout = 1.0)
    {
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
     * @return ?string szczegóły wykrycia albo null gdy usługa zamknięta/niemrawa
     */
    private function probe(string $usluga, string $ip, string $proto, int $port): ?string
    {
        switch ($usluga) {
            case 'open_resolver':
                $resp = ($this->transport)($proto, $ip, $port, self::pakietDnsRekurencyjny('example.com'), $this->timeout);

                return self::czyOpenResolver($resp) ? 'odpowiada rekurencyjnie (RA, A example.com)' : null;
            case 'open_relay':
                return ($this->relayProbe)($ip, $port, $this->timeout);
            case 'ntp_monlist':
                $resp = ($this->transport)($proto, $ip, $port, self::pakietMonlist(), $this->timeout);

                return self::czyMonlist($resp) ? 'odpowiedź monlist (mode 7)' : null;
            case 'snmp_public':
                $resp = ($this->transport)($proto, $ip, $port, self::pakietSnmpPublic(), $this->timeout);

                return self::czySnmpPublic($resp) ? 'SNMP community „public” odpowiada' : null;
            case 'redis_noauth':
                $resp = ($this->transport)($proto, $ip, $port, "PING\r\n", $this->timeout);

                return is_string($resp) && str_starts_with($resp, '+PONG') ? 'PONG bez AUTH' : null;
            case 'memcached':
                $resp = ($this->transport)($proto, $ip, $port, "version\r\n", $this->timeout);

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
