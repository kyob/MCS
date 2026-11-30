<?php

use CodeIgniter\Test\CIUnitTestCase;
use McsPluginy\genieacs_cve\Klient;
use McsPluginy\genieacs_cve\Parser;

/**
 * @internal
 */
final class GenieacsCveTest extends CIUnitTestCase
{
    public function testParserUrzadzeniePelne(): void
    {
        $dev = [
            '_deviceId' => [
                '_id'          => 'ABCD-1234',
                '_OUI'         => '001122',
                '_SerialNumber' => 'SN12345',
            ],
            'InternetGatewayDevice' => [
                'DeviceInfo' => [
                    'Manufacturer' => 'MikroTik',
                    'ModelName'    => 'RB4011',
                ],
                'SoftwareVersion' => ['FirmwareVersion' => '7.12.1'],
                'WANDevice' => [
                    1 => [
                        'WANConnectionDevice' => [
                            1 => [
                                'WANIPConnection' => [
                                    1 => ['ExternalIPAddress' => '91.231.70.55'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $parser = new Parser();
        $r      = $parser->urzadzenie($dev);

        $this->assertNotNull($r);
        $this->assertSame('ABCD-1234', $r['device_id']);
        $this->assertSame('MikroTik', $r['producent']);
        $this->assertSame('RB4011', $r['model']);
        $this->assertSame('7.12.1', $r['firmware']);
        $this->assertSame('91.231.70.55', $r['external_ip']);
    }

    public function testParserUrzadzenieBezId(): void
    {
        $parser = new Parser();
        $this->assertNull($parser->urzadzenie(['_deviceId' => ['_id' => '']]));
        $this->assertNull($parser->urzadzenie([]));
    }

    public function testParserUrzadzenieZlyIp(): void
    {
        $dev = [
            '_deviceId' => ['_id' => 'X-1'],
            'InternetGatewayDevice' => [
                'WANDevice' => [1 => ['WANConnectionDevice' => [1 => ['WANIPConnection' => [1 => ['ExternalIPAddress' => 'nie-ip']]]]]],
            ],
        ];
        $parser = new Parser();
        $r      = $parser->urzadzenie($dev);
        $this->assertNotNull($r);
        $this->assertNull($r['external_ip']);
    }

    public function testDopasujCvePoModelu(): void
    {
        $parser = new Parser();
        $cpe = ['producent' => 'MikroTik', 'model' => 'RB4011', 'firmware' => '7.12.1'];
        $kevEpss = [
            ['cve' => 'CVE-2026-1', 'kev' => true, 'epss_score' => 0.95, 'kev_vulnerability' => 'MikroTik RB4011 RouterOS privilege escalation'],
            ['cve' => 'CVE-2026-2', 'kev' => false, 'epss_score' => 0.01, 'kev_vulnerability' => 'Inny produkt'],
        ];
        $r = $parser->dopasujCve($cpe, $kevEpss, 0.5, false);
        $this->assertCount(1, $r);
        $this->assertSame('CVE-2026-1', $r[0]['cve']);
    }

    public function testDopasujCveKevOnly(): void
    {
        $parser = new Parser();
        $cpe = ['producent' => 'MikroTik', 'model' => 'RB4011', 'firmware' => ''];
        $kevEpss = [
            ['cve' => 'CVE-2026-1', 'kev' => true, 'epss_score' => 0.95, 'kev_vulnerability' => 'MikroTik RB4011 RouterOS RCE'],
            ['cve' => 'CVE-2026-2', 'kev' => false, 'epss_score' => 0.99, 'kev_vulnerability' => 'Inny producent RCE'],
        ];
        $r = $parser->dopasujCve($cpe, $kevEpss, 0.5, true);
        $this->assertCount(1, $r);
        $this->assertTrue($r[0]['kev']);
    }

    public function testKlientNieSkonfigurowany(): void
    {
        $klient = new Klient('', '', '');
        $this->assertFalse($klient->czySkonfigurowany());
        $r = $klient->pobierzUrzadzenia();
        $this->assertFalse($r['ok']);
    }

    public function testKlientPobierzUrzadzeniaMock(): void
    {
        $http = fn (string $url, array $headers, int $timeout): array => [
            'ok'        => true,
            'http_code' => 200,
            'body'      => json_encode([
                ['_deviceId' => ['_id' => 'DEV-1', '_OUI' => 'AA', '_SerialNumber' => 'S1']],
            ]),
            'error'     => '',
        ];
        $klient = new Klient('https://genieacs.example.net:7557', 'user', 'pass', $http, 10);
        $this->assertTrue($klient->czySkonfigurowany());
        $r = $klient->pobierzUrzadzenia();
        $this->assertTrue($r['ok']);
        $this->assertCount(1, $r['urzadzenia']);
    }

    public function testParserUrzadzenieValueWrap(): void
    {
        $dev = [
            '_deviceId' => ['_id' => 'DEV-2', '_OUI' => 'F0A731', '_SerialNumber' => 'SN2'],
            'InternetGatewayDevice' => [
                'DeviceInfo' => [
                    'Manufacturer' => ['_value' => 'MikroTik', '_type' => 'xsd:string'],
                    'ModelName'    => ['_value' => 'hEX', '_type' => 'xsd:string'],
                ],
                'SoftwareVersion' => ['FirmwareVersion' => ['_value' => '7.13']],
                'WANDevice' => [1 => ['WANConnectionDevice' => [1 => ['WANIPConnection' => [1 => ['ExternalIPAddress' => ['_value' => '91.231.70.99']]]]]]],
            ],
        ];
        $parser = new Parser();
        $r = $parser->urzadzenie($dev);
        $this->assertNotNull($r);
        $this->assertSame('MikroTik', $r['producent']);
        $this->assertSame('hEX', $r['model']);
        $this->assertSame('7.13', $r['firmware']);
        $this->assertSame('91.231.70.99', $r['external_ip']);
    }

    public function testDopasujCveModelGenerycznyTylkoKevProducenta(): void
    {
        $parser = new Parser();
        // Model „Router” (klasa) — CVE-2016-20017 (D-Link DSL-2750B) NIE może pasować do każdego D-Linka.
        $cpe = ['producent' => 'D-LINK', 'model' => 'Router', 'firmware' => ''];
        $kevEpss = [
            ['cve' => 'CVE-2016-20017', 'kev' => true, 'epss_score' => 0.9, 'kev_vulnerability' => 'D-Link DSL-2750B Devices Command Injection'],
            ['cve' => 'CVE-2024-XXXX', 'kev' => true, 'epss_score' => 0.9, 'kev_vulnerability' => 'D-Link DIR-600 command injection'],
        ];
        $r = $parser->dopasujCve($cpe, $kevEpss, 0.5, false);
        $cve = array_column($r, 'cve');
        $this->assertNotContains('CVE-2016-20017', $cve, 'DSL-2750B nie może pasować do każdego D-Linka');
        $this->assertSame([], $cve, 'model generyczny (Router) daje 0 trafień — brak false positive');
    }

    public function testDopasujCveKonkretnyModel(): void
    {
        $parser = new Parser();
        $cpe = ['producent' => 'TP-Link', 'model' => 'EC225-G5', 'firmware' => ''];
        $kevEpss = [
            ['cve' => 'CVE-2023-1', 'kev' => true, 'epss_score' => 0.9, 'kev_vulnerability' => 'TP-Link EC225-G5 auth bypass'],
            ['cve' => 'CVE-2023-2', 'kev' => true, 'epss_score' => 0.9, 'kev_vulnerability' => 'TP-Link Archer C50 RCE'],
        ];
        $r = $parser->dopasujCve($cpe, $kevEpss, 0.5, false);
        $cve = array_column($r, 'cve');
        $this->assertContains('CVE-2023-1', $cve);
        $this->assertNotContains('CVE-2023-2', $cve);
    }
}
