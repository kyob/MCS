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
        $transport = static fn (string $proto, string $ip, int $port, string $payload, float $t): ?string => str_repeat("\x17", 48);
        $s = new SkanerUslug($transport, static fn (): ?string => null, 0.5);
        $wynik = $s->skanujIp('91.231.70.10');

        $this->assertArrayHasKey('ntp_monlist', $wynik);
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
