<?php

use App\Libraries\Enrichment\RipestatClient;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class RipestatClientTest extends CIUnitTestCase
{
    private function odpowiedz(string $call, array $data): array
    {
        return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => $data]), 'blad' => ''];
    }

    public function testPobierzPytaWszystkieWywolania(): void
    {
        $url = [];
        $http = static function (string $u) use (&$url) {
            $url[] = $u;
            $call  = explode('/data/', $u)[1] ?? '';
            $call  = explode('/data.json', $call)[0];

            return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => ['call' => $call]]), 'blad' => ''];
        };
        $client = new RipestatClient('https://stat.ripe.net/data', 10, $http);
        $wynik  = $client->pobierz('91.231.80.9');

        $this->assertTrue($wynik['ok']);
        $this->assertCount(4, $url);
        $this->assertStringContainsString('abuse-contact-finder', $url[0]);
        $this->assertStringContainsString('resource=91.231.80.9', $url[0]);
        $this->assertArrayHasKey('network-info', $wynik['dane']);
        $this->assertArrayHasKey('routing-status', $wynik['dane']);
    }

    public function testPobierzOdrzucaZlyIp(): void
    {
        $client = new RipestatClient();
        $wynik  = $client->pobierz('nie-ip');

        $this->assertFalse($wynik['ok']);
    }

    public function testPobierzBladHttp(): void
    {
        $http = static fn () => ['ok' => false, 'http_code' => 503, 'body' => '', 'blad' => 'HTTP 503'];
        $client = new RipestatClient('https://stat.ripe.net/data', 5, $http);
        $wynik  = $client->pobierz('8.8.8.8');

        $this->assertFalse($wynik['ok']);
        $this->assertStringContainsString('HTTP 503', $wynik['blad']);
    }

    public function testSplaszczMapujePola(): void
    {
        $client = new RipestatClient();
        $dane   = [
            'abuse-contact-finder' => ['abuse_contacts' => ['abuse@example.net', 'abuse@example.net']],
            'network-info'          => ['asns' => ['198050'], 'prefix' => '91.231.80.0/22'],
            'whois'                 => ['records' => [[[
                ['key' => 'inetnum', 'value' => '91.231.80.0/22'],
                ['key' => 'country', 'value' => 'PL'],
                ['key' => 'netname', 'value' => 'PL-ALFA-SYSTEM-20110914'],
                ['key' => 'descr', 'value' => 'Alfa System'],
                ['key' => 'org', 'value' => 'ORG-MPTA12-RIPE'],
            ]]]],
            'routing-status'        => ['visibility' => ['v4' => ['ris_peers_seeing' => 324, 'total_ris_peers' => 324]]],
        ];
        $s = $client->spłaszcz($dane);

        $this->assertSame(['abuse@example.net'], $s['abuse_contacts']);
        $this->assertSame('198050', $s['asn']);
        $this->assertSame('91.231.80.0/22', $s['prefix']);
        $this->assertSame('Alfa System', $s['holder']);
        $this->assertSame('PL', $s['kraj']);
        $this->assertSame('PL-ALFA-SYSTEM-20110914', $s['netname']);
        $this->assertSame('324/324', $s['ris_peers']);
    }
}
