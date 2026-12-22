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

    /**
     * Stub Klienta RIPE: aut-num/org bez obiektów inetnum/route, z zadanym abuse-c.
     */
    private function klientStub(?string $abuseAut, ?string $abuseOrg): Klient
    {
        return new class ($abuseAut, $abuseOrg) extends Klient {
            public function __construct(private ?string $abuseAut, private ?string $abuseOrg)
            {
                parent::__construct();
            }

            public function autNum(int $asn): array
            {
                return ['ok' => true, 'org' => 'ORG-ALFA1-RIPE', 'abuse_c' => $this->abuseAut, 'blad' => ''];
            }

            public function abuseCOrga(string $org): array
            {
                return ['ok' => true, 'abuse_c' => $this->abuseOrg, 'blad' => ''];
            }

            public function inetnumyOrga(string $org): array
            {
                return ['ok' => true, 'obiekty' => [], 'blad' => ''];
            }

            public function routeAsa(int $asn): array
            {
                return ['ok' => true, 'obiekty' => [], 'blad' => ''];
            }
        };
    }

    public function testOcenBrakAbuseCToHigh(): void
    {
        $w = $this->serwis()->ocenObiekt('aut-num', 'AS198050', null, '', null);
        $this->assertTrue($w['problem']);
        $this->assertSame('high', $w['waga']);
        $this->assertSame('abuse', $w['kategoria']);
    }

    public function testOcenBrakAbuseCNullAutNumToHigh(): void
    {
        // atrybut abuse-c nieobecny w RIPE → Klient zwraca null; dla aut-num to nadal „brak abuse-c”
        $w = $this->serwis()->ocenObiekt('aut-num', 'AS198050', null, null, null);
        $this->assertTrue($w['problem']);
        $this->assertSame('high', $w['waga']);
        $this->assertSame('abuse', $w['kategoria']);
        $this->assertSame('brak abuse-c', $w['problem_opis']);
    }

    public function testOcenNullAbuseCNaRouteINetnumBezFalszywegoAlertu(): void
    {
        // route: caller przekazuje null celowo (abuse-c niebadany dla route) — bez alertu
        $w = $this->serwis()->ocenObiekt('route', '91.231.80.0/22', 'ALFA', null, 'valid');
        $this->assertFalse($w['problem']);
        // inetnum: null = brak własnego abuse-c przy dziedziczeniu z org-a — bez alertu abuse-c
        $w2 = $this->serwis()->ocenObiekt('inetnum', '91.231.80.0/22', 'ALFA', null, null);
        $this->assertFalse($w2['problem']);
    }

    public function testOcenAutNumZAbuseCBezProblemu(): void
    {
        // przypadek kontrolny: poprawny abuse-c nie może dać fałszywego alertu
        $w = $this->serwis()->ocenObiekt('aut-num', 'AS198050', null, 'AR76225-RIPE', null);
        $this->assertFalse($w['problem']);
    }

    public function testZbierzObiektyWykrywaNieobecnyAtrybutAbuseC(): void
    {
        // Klient zwraca null (atrybut nieobecny) zarówno na aut-num, jak i na org
        $s = new Serwis(null, $this->klientStub(null, null), null, static fn (): int => time(), static fn (): int => 198050);
        $wiersze = $s->zbierzObiekty(198050);

        $this->assertSame('aut-num', $wiersze[0]['typ']);
        $this->assertNull($wiersze[0]['abuse_c']);
        $this->assertTrue($wiersze[0]['problem']);
        $this->assertSame('brak abuse-c', $wiersze[0]['problem_opis']);
        $this->assertSame('high', $wiersze[0]['waga']);
    }

    public function testZbierzObiektyZAbuseCBezFalszywegoAlertu(): void
    {
        // przypadek kontrolny: abuse-c obecny na org (aut-num bez własnego) → brak problemu
        $s = new Serwis(null, $this->klientStub(null, 'AR76225-RIPE'), null, static fn (): int => time(), static fn (): int => 198050);
        $wiersze = $s->zbierzObiekty(198050);

        $this->assertSame('aut-num', $wiersze[0]['typ']);
        $this->assertSame('AR76225-RIPE', $wiersze[0]['abuse_c']);
        $this->assertFalse($wiersze[0]['problem']);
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

    public function testKlientRoaMapujeStatusy(): void
    {
        $przypadki = [
            'valid'          => 'valid',
            'invalid'        => 'invalid',
            'invalid_asn'    => 'invalid',
            'invalid_length' => 'invalid',
            'not_found'      => 'not_found',
            'unknown'        => 'not_found',
        ];
        foreach ($przypadki as $surowy => $oczekiwany) {
            $http = static fn (string $u): array => ['ok' => true, 'http_code' => 200, 'body' => json_encode([
                'data' => ['status' => $surowy],
            ]), 'blad' => ''];
            $k = new Klient('https://rest.db.ripe.net', 'https://stat.ripe.net/data', 5, $http);
            $r = $k->roa(198050, '91.231.80.0/22');

            $this->assertTrue($r['ok'], 'status: ' . $surowy);
            $this->assertSame($oczekiwany, $r['status'], 'status: ' . $surowy);
        }
    }

    public function testKlientRoaBrakStatusuToBlad(): void
    {
        $http = static fn (string $u): array => ['ok' => true, 'http_code' => 200, 'body' => json_encode([
            'data' => ['coś_innego' => 'x'],
        ]), 'blad' => ''];
        $k = new Klient('https://rest.db.ripe.net', 'https://stat.ripe.net/data', 5, $http);
        $r = $k->roa(198050, '91.231.80.0/22');

        $this->assertFalse($r['ok']);
        $this->assertNull($r['status']);
        $this->assertSame('rpki-validation: brak lub nieznany status', $r['blad']);
    }

    public function testKlientRoaNieznanyStatusToBlad(): void
    {
        $http = static fn (string $u): array => ['ok' => true, 'http_code' => 200, 'body' => json_encode([
            'data' => ['status' => 'cos_nieznanego'],
        ]), 'blad' => ''];
        $k = new Klient('https://rest.db.ripe.net', 'https://stat.ripe.net/data', 5, $http);
        $r = $k->roa(198050, '91.231.80.0/22');

        $this->assertFalse($r['ok']);
        $this->assertNull($r['status']);
        $this->assertSame('rpki-validation: brak lub nieznany status', $r['blad']);
    }

    public function testRoaInvalidAsnKonczySieWagaCritical(): void
    {
        $http = static fn (string $u): array => ['ok' => true, 'http_code' => 200, 'body' => json_encode([
            'data' => ['status' => 'invalid_asn'],
        ]), 'blad' => ''];
        $k = new Klient('https://rest.db.ripe.net', 'https://stat.ripe.net/data', 5, $http);
        $r = $k->roa(198050, '91.231.80.0/22');

        $this->assertTrue($r['ok']);
        $this->assertSame('invalid', $r['status']);

        $w = $this->serwis()->ocenObiekt('route', '91.231.80.0/22', 'ALFA', null, $r['status']);
        $this->assertTrue($w['problem']);
        $this->assertSame('critical', $w['waga']);
    }

    public function testAsnZOpcjiPusteDajeWlasnyAs(): void
    {
        // pusta opcja w środowisku testowym → fallback do AsMatcher::asn() (>= 1)
        $this->assertGreaterThanOrEqual(1, Serwis::asnZOpcji());
    }
}
