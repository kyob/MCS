<?php

use McsPluginy\torvpn\Klient;
use McsPluginy\torvpn\Parser;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class TorvpnTest extends CIUnitTestCase
{
    public function testParserTekstIpICidrIKomentarze(): void
    {
        $p = new Parser();
        $out = $p->parsuj('tor_exit', "171.25.193.25\n# komentarz\n10.0.0.0/8\n\n91.231.80.9\nnie-ip\n");

        $this->assertCount(3, $out);
        $this->assertSame(['ip' => '171.25.193.25', 'cidr' => null, 'nazwa' => null], $out[0]);
        $this->assertSame(['ip' => null, 'cidr' => '10.0.0.0/8', 'nazwa' => null], $out[1]);
        $this->assertSame('91.231.80.9', $out[2]['ip']);
    }

    public function testParserAwsJson(): void
    {
        $p = new Parser();
        $body = json_encode(['prefixes' => [
            ['ip_prefix' => '3.5.140.0/22', 'ipv6_prefix' => '2600:1ff0::/32', 'service' => 'AMAZON'],
            ['ip_prefix' => '52.94.0.0/16', 'service' => 'EC2'],
        ]]);
        $out = $p->parsuj('aws', $body);

        $this->assertCount(3, $out);
        $this->assertSame('3.5.140.0/22', $out[0]['cidr']);
        $this->assertSame('2600:1ff0::/32', $out[1]['cidr']);
        $this->assertSame('AMAZON', $out[0]['nazwa']);
    }

    public function testParserGcpJson(): void
    {
        $p = new Parser();
        $body = json_encode(['prefixes' => [
            ['ipv4Prefix' => '34.64.0.0/10', 'service' => 'GOOGLE_CLOUD'],
            ['ipv6Prefix' => '2001:4860::/32'],
        ]]);
        $out = $p->parsuj('gcp', $body);

        $this->assertCount(2, $out);
        $this->assertSame('34.64.0.0/10', $out[0]['cidr']);
        $this->assertSame('2001:4860::/32', $out[1]['cidr']);
    }

    public function testParserZlyJsonZwracaPuste(): void
    {
        $p = new Parser();
        $this->assertSame([], $p->parsuj('aws', 'nie-json'));
    }

    public function testKlientNieznaneZrodlo(): void
    {
        $k = new Klient(5, static fn () => ['ok' => true, 'http_code' => 200, 'body' => '', 'blad' => '']);
        $r = $k->pobierz('nie_ma');

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('nieznane', $r['blad']);
    }

    public function testKlientZrodlaMaUrlIKategorie(): void
    {
        $this->assertSame('tor', Klient::kategoria('tor_exit'));
        $this->assertSame('proxy_vpn', Klient::kategoria('firehol_l1'));
        $this->assertSame('hosting_aws', Klient::kategoria('aws'));
        $this->assertSame('hosting_gcp', Klient::kategoria('gcp'));
        $this->assertSame('https://check.torproject.org/torbulkexitlist', Klient::ZRODLA['tor_exit']['url']);
    }
}
