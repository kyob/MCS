<?php

use McsPluginy\ioda\Klient;
use McsPluginy\ioda\Parser;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class IodaTest extends CIUnitTestCase
{
    public function testParserAlertPelny(): void
    {
        $parser = new Parser();
        $a = $parser->alert([
            'datasource' => 'bgp',
            'entity'     => ['code' => 'AS198050', 'type' => 'asn', 'name' => 'Alfa System'],
            'time'       => 1796040000,
            'level'      => 'critical',
            'value'      => 23301,
            'condition'  => '< 0.25',
        ]);

        $this->assertNotNull($a);
        $this->assertSame('asn', $a['entity_typ']);
        $this->assertSame('AS198050', $a['entity_kod']);
        $this->assertSame('bgp', $a['datasource']);
        $this->assertSame(1796040000, $a['event_from']);
        $this->assertSame('critical', $a['level']);
        $this->assertSame(23301.0, $a['value']);
        $this->assertTrue($parser->czyOutage($a));
    }

    public function testParserAlertNormalNieJestOutagiem(): void
    {
        $parser = new Parser();
        $a = $parser->alert([
            'datasource' => 'ping-slash24',
            'entity'     => ['code' => 'PL', 'type' => 'country'],
            'time'       => 1796040000,
            'level'      => 'normal',
        ]);

        $this->assertNotNull($a);
        $this->assertFalse($parser->czyOutage($a));
    }

    public function testParserOdrzucaNiekompletne(): void
    {
        $parser = new Parser();
        $this->assertNull($parser->alert([]));
        $this->assertNull($parser->alert(['datasource' => 'bgp', 'time' => 123]));
    }

    public function testKlientPobierzAlertyParsujeData(): void
    {
        $url = null;
        $http = static function (string $u) use (&$url) {
            $url = $u;

            return [
                'ok'        => true,
                'http_code' => 200,
                'body'      => json_encode(['type' => 'outages.alerts', 'error' => null, 'data' => [
                    ['datasource' => 'bgp', 'entity' => ['code' => 'AS198050', 'type' => 'asn'], 'time' => 1796040000, 'level' => 'critical', 'value' => 100],
                ]]),
                'blad'      => '',
            ];
        };
        $klient = new Klient('https://api.ioda.example/v2', 10, $http);
        $res    = $klient->pobierzAlerty('asn', 'AS198050', 1796030000, 1796050000);

        $this->assertTrue($res['ok']);
        $this->assertCount(1, $res['data']);
        $this->assertStringContainsString('/outages/alerts?', $url);
        $this->assertStringContainsString('entityType=asn', $url);
        $this->assertStringContainsString('entityCode=AS198050', $url);
        $this->assertStringContainsString('from=1796030000', $url);
    }

    public function testKlientBladIErrorJson(): void
    {
        $http = static fn () => ['ok' => true, 'http_code' => 200, 'body' => json_encode(['error' => 'bad params']), 'blad' => ''];
        $klient = new Klient('https://x/v2', 5, $http);
        $res    = $klient->pobierzAlerty('asn', 'AS198050', 1, 2);

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('bad params', $res['blad']);
    }
}
