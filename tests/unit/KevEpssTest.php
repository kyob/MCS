<?php

use CodeIgniter\Test\CIUnitTestCase;
use McsPluginy\kev_epss\Klient;
use McsPluginy\kev_epss\Parser;

/**
 * @internal
 */
final class KevEpssTest extends CIUnitTestCase
{
    public function testParserKevJson(): void
    {
        $json = json_encode([
            'title'        => 'CISA KEV',
            'vulnerabilities' => [
                [
                    'cveID'                        => 'CVE-2026-12345',
                    'dateAdded'                    => '2026-11-01',
                    'dueDate'                      => '2026-11-22',
                    'vulnerabilityName'            => 'Test TestRouter RCE',
                    'requiredAction'               => 'Apply patch',
                    'knownRansomwareCampaignUse'   => 'Known',
                ],
                [
                    'cveID' => 'CVE-2026-99999',
                    'vulnerabilityName' => 'Bez dat',
                ],
            ],
        ]);

        $parser = new Parser();
        $r      = $parser->kev((string) $json);

        $this->assertTrue($r['ok']);
        $this->assertCount(2, $r['rekordy']);
        $this->assertSame('CVE-2026-12345', $r['rekordy'][0]['cve']);
        $this->assertSame('2026-11-01', $r['rekordy'][0]['date_released']);
        $this->assertSame('Known', $r['rekordy'][0]['ransomware']);
        $this->assertNull($r['rekordy'][1]['date_released']);
    }

    public function testParserKevNiepoprawnyJson(): void
    {
        $parser = new Parser();
        $r      = $parser->kev('nie json');
        $this->assertFalse($r['ok']);
    }

    public function testParserEpssCsvGz(): void
    {
        $csv = "#model_version: v2026.11.01\ncve,score,percentile\nCVE-2026-12345,0.95000,0.99000\nCVE-2026-99999,0.00100,0.01000\n";
        $gz  = gzencode($csv);

        $parser = new Parser();
        $r      = $parser->epss((string) $gz);

        $this->assertTrue($r['ok']);
        $this->assertCount(2, $r['rekordy']);
        $this->assertSame(0.95, $r['rekordy']['CVE-2026-12345']['score']);
        $this->assertSame(0.99, $r['rekordy']['CVE-2026-12345']['percentile']);
    }

    public function testParserEpssZwyklyCsv(): void
    {
        $csv = "cve,score,percentile\nCVE-2026-1,0.5,0.5\n";
        $parser = new Parser();
        $r      = $parser->epss($csv);
        $this->assertTrue($r['ok']);
        $this->assertArrayHasKey('CVE-2026-1', $r['rekordy']);
    }

    public function testKlientKevUrl(): void
    {
        $this->assertStringContainsString('cisa.gov', Klient::KEV_URL);
        $this->assertStringContainsString('epss.empiricalsecurity.com', Klient::EPSS_URL);
    }

    public function testKlientPobierzKevMockHttp(): void
    {
        $http = fn (string $url, int $timeout): array => [
            'ok'        => true,
            'http_code' => 200,
            'body'      => '{"vulnerabilities":[]}',
            'error'     => '',
        ];
        $klient = new Klient($http, 10);
        $r      = $klient->pobierzKev();
        $this->assertTrue($r['ok']);
    }

    public function testKlientBladHttp(): void
    {
        $http = fn (string $url, int $timeout): array => [
            'ok'        => true,
            'http_code' => 503,
            'body'      => '',
            'error'     => '',
        ];
        $klient = new Klient($http, 10);
        $r      = $klient->pobierzKev();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('503', $r['blad']);
    }
}
