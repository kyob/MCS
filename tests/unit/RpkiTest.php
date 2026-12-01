<?php

use McsPluginy\rpki\Klient;
use McsPluginy\rpki\Serwis;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class RpkiTest extends CIUnitTestCase
{
    public function testKlientWalidacjaRoaValid(): void
    {
        $url = null;
        $http = static function (string $u) use (&$url) {
            $url = $u;

            return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                'resource' => '198050',
                'prefix' => '91.231.80.0/22',
                'validating_roas' => [['origin' => '198050', 'prefix' => '91.231.80.0/22', 'validity' => 'valid', 'max_length' => 22]],
                'status' => 'valid',
            ]]), 'blad' => ''];
        };
        $k = new Klient('https://stat.ripe.net/data', 10, $http);
        $r = $k->walidacjaRoa('AS198050', '91.231.80.0/22');

        $this->assertTrue($r['ok']);
        $this->assertSame('valid', $r['status']);
        $this->assertSame('198050', $r['roa_origin']);
        $this->assertSame(22, $r['roa_maxlen']);
        $this->assertStringContainsString('resource=AS198050', $url);
        $this->assertStringContainsString('prefix=91.231.80.0%2F22', $url);
    }

    public function testKlientWalidacjaRoaBlad400(): void
    {
        $http = static fn () => ['ok' => false, 'http_code' => 400, 'body' => '{"messages":[["error","złe parametry"]]}', 'blad' => 'HTTP 400'];
        $k = new Klient('https://x/data', 5, $http);
        $r = $k->walidacjaRoa('AS1', '10.0.0.0/8');

        $this->assertFalse($r['ok']);
    }

    public function testKlientPonawiaGetDwaRazy(): void
    {
        $calls = 0;
        $http  = static function () use (&$calls) {
            $calls++;
            if ($calls < 2) {
                return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => 'Operation timed out'];
            }

            return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                'status' => 'valid',
                'validating_roas' => [],
            ]]), 'blad' => ''];
        };
        $k = new Klient('https://x/data', 5, $http);
        $r = $k->walidacjaRoa('AS1', '10.0.0.0/8');

        $this->assertTrue($r['ok']);
        $this->assertSame('valid', $r['status']);
        $this->assertSame(2, $calls);
    }

    public function testKlientCurlWymuszaIpv4ITimeout(): void
    {
        $opcje = Klient::curlOpcje(20);

        $this->assertSame(CURL_IPRESOLVE_V4, $opcje[CURLOPT_IPRESOLVE]);
        $this->assertSame(20, $opcje[CURLOPT_TIMEOUT]);
        $this->assertSame(5, $opcje[CURLOPT_CONNECTTIMEOUT]);
    }

    public function testKlientRoutingStatus(): void
    {
        $http = static fn () => ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
            'first_seen' => ['prefix' => '91.231.80.0/22', 'origin' => '198050'],
            'visibility' => ['v4' => ['ris_peers_seeing' => 324, 'total_ris_peers' => 324]],
        ]]), 'blad' => ''];
        $k = new Klient('https://x/data', 5, $http);
        $r = $k->routingStatus('91.231.80.0/22');

        $this->assertTrue($r['ok']);
        $this->assertTrue($r['announced']);
        $this->assertSame(324, $r['ris_peers']);
        $this->assertSame(324, $r['ris_total']);
    }

    public function testKlientRoutingStatusIpv6CzytaV6(): void
    {
        $http = static fn () => ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
            'first_seen' => ['prefix' => '2a0f:1700::/29', 'origin' => '198050'],
            'visibility' => [
                'v4' => ['ris_peers_seeing' => 0, 'total_ris_peers' => 0],
                'v6' => ['ris_peers_seeing' => 210, 'total_ris_peers' => 220],
            ],
        ]]), 'blad' => ''];
        $k = new Klient('https://x/data', 5, $http);
        $r = $k->routingStatus('2a0f:1700::/29');

        $this->assertTrue($r['ok']);
        $this->assertSame(210, $r['ris_peers']);
        $this->assertSame(220, $r['ris_total']);
    }

    public function testOcenInvalidJestKrytyczny(): void
    {
        $s = new Serwis();
        [$problem, $opis, $waga, $kat] = $s->ocen(['status' => 'invalid'], ['announced' => true, 'ris_peers' => 300, 'ris_total' => 324]);

        $this->assertTrue($problem);
        $this->assertSame('critical', $waga);
        $this->assertSame('hijack', $kat);
    }

    public function testOcenBrakOgloszenia(): void
    {
        $s = new Serwis();
        [$problem, $opis, $waga] = $s->ocen(['status' => 'valid'], ['announced' => false, 'ris_peers' => 0, 'ris_total' => 324]);

        $this->assertTrue($problem);
        $this->assertSame('high', $waga);
        $this->assertStringContainsString('nieogłoszony', $opis);
    }

    public function testOcenNiskaWidocznosc(): void
    {
        $s = new Serwis();
        [$problem, $opis, $waga] = $s->ocen(['status' => 'valid'], ['announced' => true, 'ris_peers' => 100, 'ris_total' => 324]);

        $this->assertTrue($problem);
        $this->assertSame('high', $waga);
        $this->assertStringContainsString('100/324', $opis);
    }

    public function testOcenCzysto(): void
    {
        $s = new Serwis();
        [$problem] = $s->ocen(['status' => 'valid'], ['announced' => true, 'ris_peers' => 324, 'ris_total' => 324]);

        $this->assertFalse($problem);
    }

    public function testOcenNotFoundBezProblemu(): void
    {
        $s = new Serwis();
        [$problem] = $s->ocen(['status' => 'not_found'], ['announced' => true, 'ris_peers' => 324, 'ris_total' => 324]);

        $this->assertFalse($problem);
    }
}
