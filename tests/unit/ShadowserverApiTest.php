<?php

use McsPluginy\shadowserver_api\Klient;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ShadowserverApiTest extends CIUnitTestCase
{
    public function testHmac2ZgodnyZDokumentacja(): void
    {
        // Wzorzec z api_utils wiki: hmac = sha256-hmac(secret, body)
        $body   = json_encode(['apikey' => '0123456789']);
        $secret = 'sekret';
        $oczekiwane = hash_hmac('sha256', $body, $secret);

        $headers = [];
        $http = static function (string $url, array $h, string $b, int $t) use (&$headers, $oczekiwane): array {
            $headers = $h;

            return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['pong' => 'ok']), 'blad' => ''];
        };
        $k = new Klient('0123456789', $secret, 10, $http);
        $r = $k->call('test/ping');

        $this->assertTrue($r['ok']);
        $this->assertContains('HMAC2: ' . $oczekiwane, $headers);
    }

    public function testBezKluczaBlad(): void
    {
        $k = new Klient('', '', 10, static fn (): array => ['ok' => true, 'http_code' => 200, 'body' => '{}', 'blad' => '']);
        $r = $k->call('test/ping');

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('brak klucza', $r['blad']);
        $this->assertFalse($k->maKlucz());
    }

    public function testBladHttpNiż200(): void
    {
        $http = static fn (): array => ['ok' => true, 'http_code' => 403, 'body' => '{"error":"bad hmac"}', 'blad' => ''];
        $k = new Klient('key', 'secret', 10, $http);
        $r = $k->call('test/ping');

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('403', $r['blad']);
    }

    public function testRaportyAsnParsujeBezposredniaListeEventow(): void
    {
        $http = static fn (): array => ['ok' => true, 'http_code' => 200, 'body' => json_encode([['ip' => '91.231.80.10', 'port' => 25, 'tag' => ['smtp'], 'type' => 'scan', 'timestamp' => '2026-11-30']]), 'blad' => ''];
        $k = new Klient('key', 'secret', 10, $http);
        $r = $k->raportyAsn(198050, '2026-11-24:2026-12-01');

        $this->assertTrue($r['ok']);
        $this->assertCount(1, $r['dane']);
        $this->assertSame('91.231.80.10', $r['dane'][0]['ip']);
    }

    public function testRaportyAsnOdrzucaSlownikZamiastListy(): void
    {
        $http = static fn (): array => ['ok' => true, 'http_code' => 200, 'body' => '{"data": []}', 'blad' => ''];
        $k = new Klient('key', 'secret', 10, $http);
        $r = $k->raportyAsn(198050, '2026-11-24:2026-12-01');

        $this->assertFalse($r['ok']);
        $this->assertSame([], $r['dane']);
    }
}
