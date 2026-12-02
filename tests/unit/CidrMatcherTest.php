<?php

use App\Libraries\Siec\CidrMatcher;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class CidrMatcherTest extends CIUnitTestCase
{
    public function testIpv4WCidr(): void
    {
        $m = new CidrMatcher();
        $this->assertTrue($m->ipWCidr('91.231.80.10', '91.231.80.0/22'));
        $this->assertTrue($m->ipWCidr('91.231.83.255', '91.231.80.0/22'));
        $this->assertFalse($m->ipWCidr('91.231.84.1', '91.231.80.0/22'));
        $this->assertTrue($m->ipWCidr('198.51.100.10', '198.51.100.10'));
        $this->assertFalse($m->ipWCidr('198.51.100.11', '198.51.100.10'));
    }

    public function testIpv6WCidr(): void
    {
        $m = new CidrMatcher();
        $this->assertTrue($m->ipWCidr('2a0f:1700::1', '2a0f:1700::/29'));
        $this->assertFalse($m->ipWCidr('2a0f:1f00::1', '2a0f:1700::/29'));
    }

    public function testParsujIWaliduj(): void
    {
        $m = new CidrMatcher();
        $lista = $m->parsujListe("91.231.80.0/22\n176.97.24.0/21, 2a0f:1700::/29");
        $this->assertSame(['91.231.80.0/22', '176.97.24.0/21', '2a0f:1700::/29'], $lista);
        $this->assertTrue($m->czyPoprawnyCidr('91.231.80.0/22'));
        $this->assertFalse($m->czyPoprawnyCidr('not-a-cidr'));
        $this->assertFalse($m->czyPoprawnyCidr('10.0.0.0/99'));
        $this->assertSame(['foo'], $m->niepoprawne(['91.231.80.0/22', 'foo']));
    }

    public function testIpWLiscie(): void
    {
        $m = new CidrMatcher();
        $cidry = ['91.231.80.0/22', '176.97.24.0/21'];
        $this->assertTrue($m->ipWLiscie('176.97.25.5', $cidry));
        $this->assertFalse($m->ipWLiscie('8.8.8.8', $cidry));
        $this->assertFalse($m->ipWLiscie('nie-ip', $cidry));
    }

    public function testEnumerujIpv4(): void
    {
        $m   = new CidrMatcher();
        $ips = iterator_to_array($m->enumerujIpv4('198.51.100.0/30'), false);
        $this->assertSame(
            ['198.51.100.0', '198.51.100.1', '198.51.100.2', '198.51.100.3'],
            $ips,
        );
        $this->assertSame([], iterator_to_array($m->enumerujIpv4('10.0.0.0/8'), false));
        $this->assertSame(['203.0.113.9'], iterator_to_array($m->enumerujIpv4('203.0.113.9'), false));
    }

    public function testMaskaNienumerycznaNieDopasowujeNiczego(): void
    {
        $m = new CidrMatcher();

        foreach (['10.0.0.0/x', '10.0.0.0/', '10.0.0.0/-1', '10.0.0.0/1a', '10.0.0.0/ 8x'] as $zly) {
            $this->assertFalse($m->ipWCidr('203.0.113.5', $zly), $zly);
        }
        $this->assertFalse($m->ipWCidr('2001:db8::1', '2001:db8::/x'));
        $this->assertTrue($m->ipWCidr('203.0.113.5', '0.0.0.0/0'), 'jawne /0 nadal działa');
    }

    public function testCzyAdresBrzegowy(): void
    {
        $m     = new CidrMatcher();
        $cidry = ['91.231.80.0/22', '176.97.24.0/21'];

        // adres sieci i broadcast w /24 wewnątrz /22
        $this->assertTrue($m->czyAdresBrzegowy('91.231.80.0', $cidry));
        $this->assertTrue($m->czyAdresBrzegowy('91.231.83.255', $cidry));
        // hosty nie są brzegowe
        $this->assertFalse($m->czyAdresBrzegowy('91.231.80.10', $cidry));
        // .83.0 to host wewnątrz /22 (brzegowe są tylko .80.0 i .83.255)
        $this->assertFalse($m->czyAdresBrzegowy('91.231.83.0', $cidry));
        // brzegowe /22
        $this->assertTrue($m->czyAdresBrzegowy('91.231.80.0', ['91.231.80.0/22']));
        $this->assertTrue($m->czyAdresBrzegowy('91.231.83.255', ['91.231.80.0/22']));
        // IP spoza listy
        $this->assertFalse($m->czyAdresBrzegowy('8.8.8.8', $cidry));
        // /31 i /32 nie mają adresu broadcast (RFC 3021)
        $this->assertFalse($m->czyAdresBrzegowy('198.51.100.0', ['198.51.100.0/31']));
        $this->assertFalse($m->czyAdresBrzegowy('198.51.100.1', ['198.51.100.0/31']));
        $this->assertFalse($m->czyAdresBrzegowy('203.0.113.9', ['203.0.113.9/32']));
        // /30 ma sieć i broadcast
        $this->assertTrue($m->czyAdresBrzegowy('198.51.100.0', ['198.51.100.0/30']));
        $this->assertTrue($m->czyAdresBrzegowy('198.51.100.3', ['198.51.100.0/30']));
        $this->assertFalse($m->czyAdresBrzegowy('198.51.100.1', ['198.51.100.0/30']));
        // IPv6 i śmieci nie są brzegowe
        $this->assertFalse($m->czyAdresBrzegowy('2a0f:1700::', $cidry));
        $this->assertFalse($m->czyAdresBrzegowy('nie-ip', $cidry));
        $this->assertFalse($m->czyAdresBrzegowy('91.231.80.0', []));
    }

    public function testCzyBrzegowy24Wewnatrz(): void
    {
        $m = new CidrMatcher();
        // /24 wewnątrz własnego /21 — granice /24 to adresy brzegowe
        $this->assertTrue($m->czyBrzegowy24Wewnatrz('176.97.29.255', ['176.97.24.0/21']));
        $this->assertTrue($m->czyBrzegowy24Wewnatrz('176.97.29.0', ['176.97.24.0/21']));
        $this->assertTrue($m->czyBrzegowy24Wewnatrz('91.231.83.255', ['91.231.80.0/22']));
        // host wewnątrz /24 nie jest brzegowy
        $this->assertFalse($m->czyBrzegowy24Wewnatrz('176.97.29.10', ['176.97.24.0/21']));
        // .255 poza własnym prefiksem
        $this->assertFalse($m->czyBrzegowy24Wewnatrz('8.8.8.255', ['176.97.24.0/21']));
        // w /24 sama metoda nic nie łapie (brzegowe /24 łapie czyAdresBrzegowy)
        $this->assertFalse($m->czyBrzegowy24Wewnatrz('91.231.80.255', ['91.231.80.0/24']));
        $this->assertFalse($m->czyBrzegowy24Wewnatrz('nie-ip', ['176.97.24.0/21']));
        $this->assertFalse($m->czyBrzegowy24Wewnatrz('176.97.29.255', []));
    }
}
