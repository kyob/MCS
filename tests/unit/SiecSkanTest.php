<?php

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
}
