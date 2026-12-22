<?php

use App\Libraries\OpcjeMcs;
use McsPluginy\siec_skan\Serwis;
use McsPluginy\siec_skan\SkanerUslug;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SiecSkanTest extends CIUnitTestCase
{
    public function testCzyOpenResolverWymagaRaIAdpowiedzi(): void
    {
        $this->assertFalse(SkanerUslug::czyOpenResolver(null));
        $this->assertFalse(SkanerUslug::czyOpenResolver('krótko'));
        // flags bez RA (0x0100), qd=1, an=0
        $bezRa = "\x12\x34\x01\x00" . pack('n', 1) . pack('n', 0) . pack('n', 0) . pack('n', 0);
        $this->assertFalse(SkanerUslug::czyOpenResolver($bezRa));
        // flags RA (0x0180), qd=1, an=1
        $zRa = "\x12\x34\x01\x80" . pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('n', 0);
        $this->assertTrue(SkanerUslug::czyOpenResolver($zRa));
    }

    public function testSkanujeTylkoWykryteUslugi(): void
    {
        $transport = static function (string $proto, string $ip, int $port, string $payload, float $t): ?string {
            if ($port === 6379) {
                return "+PONG\r\n";
            }
            if ($port === 53) {
                return "\x12\x34\x01\x80" . pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('n', 0);
            }

            return null;
        };
        $relay = static fn (string $ip, int $port, float $t): ?string => null;
        $s = new SkanerUslug($transport, $relay, 0.5);
        $wynik = $s->skanujIp('91.231.70.10');

        $this->assertArrayHasKey('redis_noauth', $wynik);
        $this->assertArrayHasKey('open_resolver', $wynik);
        $this->assertArrayNotHasKey('open_relay', $wynik);
        $this->assertArrayNotHasKey('memcached', $wynik);
        $this->assertSame('PONG bez AUTH', $wynik['redis_noauth']['szczegoly']);
    }

    public function testRelayWykrytyGdyRcptZaakceptowany(): void
    {
        $relay = static fn (string $ip, int $port, float $t): ?string => 'RCPT do domeny obcej zaakceptowany: 250 OK';
        $s = new SkanerUslug(static fn (): ?string => null, $relay, 0.5);
        $wynik = $s->skanujIp('91.231.70.10');

        $this->assertArrayHasKey('open_relay', $wynik);
    }

    public function testMonlistWymagaMode7(): void
    {
        // realna odpowiedź monlist: R=1, VN=2, mode 7; impl. XNTPD=3; kod 0x2a; 2 elementy
        $odpowiedz = "\x97\x00\x03\x2a" . pack('n', 2) . "\x00\x00" . str_repeat("\x00", 40);
        $transport = static fn (string $proto, string $ip, int $port, string $payload, float $t): ?string => $port === 123 ? $odpowiedz : null;
        $s = new SkanerUslug($transport, static fn (): ?string => null, 0.5);
        $wynik = $s->skanujIp('91.231.70.10');

        $this->assertArrayHasKey('ntp_monlist', $wynik);
    }

    /**
     * Przechwytuje payloady wysłane przez skaner (transport zwraca null).
     *
     * @return array<int, string> payload wg portu
     */
    private function przechwycPayloady(): array
    {
        $payloady  = [];
        $transport = static function (string $proto, string $ip, int $port, string $payload, float $t) use (&$payloady): ?string {
            $payloady[$port] = $payload;

            return null;
        };
        $s = new SkanerUslug($transport, static fn (): ?string => null, 0.5);
        $s->skanujIp('192.0.2.1');

        return $payloady;
    }

    public function testPakietSnmpPublicDokladneBajty(): void
    {
        $payloady = $this->przechwycPayloady();
        // SNMPv2c GET sysDescr.0, community "public", request-id 1
        $oczekiwany = hex2bin(
            '3026' . '020101' . '0406' . '7075626c6963' . 'a019'
            . '020101' . '020100' . '020100' . '300e' . '300c'
            . '06082b06010201010100' . '0500'
        );

        $this->assertSame($oczekiwany, $payloady[161]);
    }

    public function testPakietMonlistNaglowekIDlugosc(): void
    {
        $payloady = $this->przechwycPayloady();
        $p        = $payloady[123];

        $this->assertSame(48, strlen($p));
        $this->assertSame("\x17\x00\x03\x2a", substr($p, 0, 4));
    }

    public function testWykrywaPoprawnaOdpowiedzSnmp(): void
    {
        // GetResponse (0xA2) z community "public" i wartością sysDescr („OK”)
        $odpowiedz = hex2bin(
            '3028' . '020101' . '0406' . '7075626c6963' . 'a21b'
            . '020101' . '020100' . '020100' . '3010' . '300e'
            . '06082b06010201010100' . '04024f4b'
        );
        $transport = static fn (string $proto, string $ip, int $port, string $payload, float $t): ?string => $port === 161 ? $odpowiedz : null;
        $s = new SkanerUslug($transport, static fn (): ?string => null, 0.5);
        $wynik = $s->skanujIp('192.0.2.1');

        $this->assertArrayHasKey('snmp_public', $wynik);
    }

    public function testEchoZadaniaNieDajeTrafienia(): void
    {
        // transport odsyła żądanie echem — ani SNMP, ani monlist nie mogą trafić
        $transport = static fn (string $proto, string $ip, int $port, string $payload, float $t): ?string => $payload;
        $s = new SkanerUslug($transport, static fn (): ?string => null, 0.5);
        $wynik = $s->skanujIp('192.0.2.1');

        $this->assertArrayNotHasKey('snmp_public', $wynik);
        $this->assertArrayNotHasKey('ntp_monlist', $wynik);
    }

    public function testMonlistZBledemLubBezElementowNieDajeTrafienia(): void
    {
        // kod błędu 1 (górne 4 bity bajtu 4)
        $zBledem = "\x97\x00\x03\x2a" . pack('n', 0x1000) . "\x00\x00" . str_repeat("\x00", 40);
        // brak błędu, ale liczba elementów = 0
        $bezElementow = "\x97\x00\x03\x2a" . pack('n', 0) . "\x00\x00" . str_repeat("\x00", 40);
        foreach ([$zBledem, $bezElementow] as $odpowiedz) {
            $transport = static fn (string $proto, string $ip, int $port, string $payload, float $t): ?string => $port === 123 ? $odpowiedz : null;
            $s = new SkanerUslug($transport, static fn (): ?string => null, 0.5);
            $wynik = $s->skanujIp('192.0.2.1');

            $this->assertArrayNotHasKey('ntp_monlist', $wynik);
        }
    }

    public function testZakresyDoSkanuAsRozwijaPrefixyWlasnegoAsBezIpv6(): void
    {
        $nasze = ['91.231.70.0/23', '176.97.24.0/21', '2a0f:1700::/29'];
        $wynik = Serwis::zakresyDoSkanu('AS', $nasze);
        sort($wynik);

        $this->assertSame(['176.97.24.0/21', '91.231.70.0/23'], $wynik);
        // pisownia małą literą też działa
        $wynik2 = Serwis::zakresyDoSkanu('as', $nasze);
        sort($wynik2);
        $this->assertSame($wynik, $wynik2);
    }

    public function testZakresyDoSkanuCidrTylkoWlasnyAsIMaska(): void
    {
        $nasze = ['91.231.70.0/23'];

        $this->assertSame(['91.231.70.0/24'], Serwis::zakresyDoSkanu('91.231.70.0/24', $nasze));
        $this->assertSame(['91.231.70.0/24', '91.231.71.0/24'], Serwis::zakresyDoSkanu('91.231.70.0/24, 91.231.71.0/24', $nasze));
        $this->assertSame([], Serwis::zakresyDoSkanu('8.8.8.0/24', $nasze));      // obcy AS
        $this->assertSame([], Serwis::zakresyDoSkanu('91.231.64.0/20', $nasze));   // maska < /21
        $this->assertSame([], Serwis::zakresyDoSkanu('', $nasze));                 // puste = wyłączone
        // „AS” + CIDR: oba zakresy przechodzą (dedup IP dzieje się przy enumeracji)
        $mix = Serwis::zakresyDoSkanu('AS, 91.231.70.0/24', $nasze);
        sort($mix);
        $this->assertSame(['91.231.70.0/23', '91.231.70.0/24'], $mix);
    }

    public function testZakresyDoSkanuWlasnyNumerAsn(): void
    {
        $nasze      = ['91.231.70.0/23', '176.97.24.0/21'];
        $oczekiwane = ['176.97.24.0/21', '91.231.70.0/23'];

        // sam numer własnego ASN i forma AS<numer> rozwijają wszystkie prefixy
        foreach (['198050', 'AS198050', 'as198050'] as $token) {
            $wynik = Serwis::zakresyDoSkanu($token, $nasze, 198050);
            sort($wynik);
            $this->assertSame($oczekiwane, $wynik, 'token: ' . $token);
        }

        // obcy numer AS jest ignorowany
        $this->assertSame([], Serwis::zakresyDoSkanu('AS64496', $nasze, 198050));
        $this->assertSame([], Serwis::zakresyDoSkanu('64496', $nasze, 198050));

        // wywołanie z dwoma argumentami (ptr_check) działa jak dotąd:
        // sam numer nie rozwija prefixów, „AS” tak
        $this->assertSame([], Serwis::zakresyDoSkanu('198050', $nasze));
        $this->assertSame([], Serwis::zakresyDoSkanu('AS198050', $nasze));
        $dwa = Serwis::zakresyDoSkanu('AS', $nasze);
        sort($dwa);
        $this->assertSame($oczekiwane, $dwa);
    }

    /**
     * Ścieżka równoległa na prawdziwych gniazdach: 40 adresów loopback (dwie grupy),
     * fałszywy Redis tylko na jednym. Adresy 127.66.0.x, żeby nie trafić w usługi hosta.
     */
    public function testSkanujWieleRownolegleWykrywaTylkoOtwartaUsluge(): void
    {
        $kod = <<<'PHP'
$s = @stream_socket_server('tcp://127.66.0.35:6379', $e, $m);
echo $s === false ? "BLAD\n" : "OK\n";
while ($s !== false) {
    $c = @stream_socket_accept($s, 10);
    if ($c === false) { break; }
    fread($c, 64);
    fwrite($c, "+PONG\r\n");
    fclose($c);
}
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $kod], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rury);
        $this->assertIsResource($proc);

        try {
            if (trim((string) fgets($rury[1])) !== 'OK') {
                $this->markTestSkipped('port 6379 na 127.66.0.35 jest zajęty');
            }
            $relay = static fn (string $ip, int $port, float $t): ?string => null;
            $ips   = array_map(static fn (int $i): string => '127.66.0.' . $i, range(1, 40));
            $start = microtime(true);
            $wynik = (new SkanerUslug(null, $relay, 0.5))->skanujWiele($ips);

            $this->assertSame(['127.66.0.35' => ['redis_noauth' => ['otwarta' => true, 'szczegoly' => 'PONG bez AUTH']]], $wynik);
            $this->assertLessThan(5.0, microtime(true) - $start, 'dwie grupy mają zmieścić się w limitach czasu');
        } finally {
            proc_terminate($proc);
            array_map('fclose', $rury);
            proc_close($proc);
        }
    }

    public function testSkanujWieleZTransportemJakSkanujIp(): void
    {
        $transport = static function (string $proto, string $ip, int $port, string $payload, float $t): ?string {
            if ($port === 6379) {
                return "+PONG\r\n";
            }
            if ($port === 53) {
                return "\x12\x34\x01\x80" . pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('n', 0);
            }

            return null;
        };
        $s   = new SkanerUslug($transport, static fn (): ?string => null, 0.5);
        $ips = ['91.231.70.10', '91.231.70.11'];

        $oczekiwane = [];
        foreach ($ips as $ip) {
            $w = $s->skanujIp($ip);
            if ($w !== []) {
                $oczekiwane[$ip] = $w;
            }
        }

        $this->assertSame($oczekiwane, $s->skanujWiele($ips));
    }

    public function testWzorzecOpcjiCidry(): void
    {
        $this->assertTrue(OpcjeMcs::waliduj('mcs.siecSkan.cidry', 'AS')['ok']);
        $this->assertTrue(OpcjeMcs::waliduj('mcs.siecSkan.cidry', 'AS198050')['ok']);
        $this->assertTrue(OpcjeMcs::waliduj('mcs.siecSkan.cidry', '198050')['ok']);
        $this->assertTrue(OpcjeMcs::waliduj('mcs.siecSkan.cidry', '91.231.70.0/24, 91.231.80.0/22')['ok']);
        $this->assertTrue(OpcjeMcs::waliduj('mcs.siecSkan.cidry', '91.231.70.0/24; AS')['ok']);
        $this->assertFalse(OpcjeMcs::waliduj('mcs.siecSkan.cidry', 'abc')['ok']);
        $this->assertFalse(OpcjeMcs::waliduj('mcs.siecSkan.cidry', 'AS198050x')['ok']);
    }
}
