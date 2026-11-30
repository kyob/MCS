<?php

use McsPluginy\ripe_audit\Klient;
use McsPluginy\ripe_audit\Serwis;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class RipeAuditTest extends CIUnitTestCase
{
    private function serwis(): Serwis
    {
        return new Serwis(null, null, null, static fn (): int => time(), static fn (): int => 198050);
    }

    public function testOcenBrakAbuseCToHigh(): void
    {
        $w = $this->serwis()->ocenObiekt('aut-num', 'AS198050', null, '', null);
        $this->assertTrue($w['problem']);
        $this->assertSame('high', $w['waga']);
        $this->assertSame('abuse', $w['kategoria']);
    }

    public function testOcenPustyDescrToLow(): void
    {
        $w = $this->serwis()->ocenObiekt('inetnum', '91.231.80.0/22', '', null, null);
        $this->assertTrue($w['problem']);
        $this->assertSame('low', $w['waga']);
        $this->assertSame('pusty descr', $w['problem_opis']);
    }

    public function testOcenRoaInvalidToCritical(): void
    {
        $w = $this->serwis()->ocenObiekt('route', '91.231.80.0/22', 'ALFA', null, 'invalid');
        $this->assertTrue($w['problem']);
        $this->assertSame('critical', $w['waga']);
    }

    public function testOcenBrakRoaToMedium(): void
    {
        $w = $this->serwis()->ocenObiekt('route', '2a10::/64', 'EPIX', null, 'unknown');
        $this->assertTrue($w['problem']);
        $this->assertSame('medium', $w['waga']);
        $this->assertStringContainsString('brak ROA', $w['problem_opis']);
    }

    public function testOcenCzysto(): void
    {
        $w = $this->serwis()->ocenObiekt('route', '91.231.80.0/22', 'ALFA', null, 'valid');
        $this->assertFalse($w['problem']);
        $w2 = $this->serwis()->ocenObiekt('inetnum', '91.231.80.0/22', 'ALFA', 'AR76225-RIPE', null);
        $this->assertFalse($w2['problem']);
    }

    public function testKlientRouteAsaParsujeObiekty(): void
    {
        $http = static fn (string $u): array => ['ok' => true, 'http_code' => 200, 'body' => json_encode([
            'objects' => ['object' => [[
                'type' => 'route',
                'primary-key' => ['attribute' => [['name' => 'route', 'value' => '91.231.80.0/22']]],
                'attributes' => ['attribute' => [
                    ['name' => 'route', 'value' => '91.231.80.0/22'],
                    ['name' => 'descr', 'value' => 'ALFA-SYSTEM'],
                ]],
            ]]],
        ]), 'blad' => ''];
        $k = new Klient('https://rest.db.ripe.net', 'https://stat.ripe.net/data', 5, $http);
        $r = $k->routeAsa(198050);

        $this->assertTrue($r['ok']);
        $this->assertCount(1, $r['obiekty']);
        $this->assertSame('91.231.80.0/22', $r['obiekty'][0]['prefix']);
        $this->assertSame('ALFA-SYSTEM', $r['obiekty'][0]['descr']);
    }

    public function testKlientRoaStatus(): void
    {
        $http = static fn (string $u): array => ['ok' => true, 'http_code' => 200, 'body' => json_encode([
            'data' => ['status' => 'valid', 'validating_roas' => [['validity' => 'valid']]],
        ]), 'blad' => ''];
        $k = new Klient('https://rest.db.ripe.net', 'https://stat.ripe.net/data', 5, $http);
        $r = $k->roa(198050, '91.231.80.0/22');

        $this->assertTrue($r['ok']);
        $this->assertSame('valid', $r['status']);
    }

    public function testAsnZOpcjiPusteDajeWlasnyAs(): void
    {
        // pusta opcja w środowisku testowym → fallback do AsMatcher::asn() (>= 1)
        $this->assertGreaterThanOrEqual(1, Serwis::asnZOpcji());
    }
}
