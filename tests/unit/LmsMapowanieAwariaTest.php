<?php

use App\Libraries\Enrichment\LmsMapowanieClient;
use App\Libraries\Enrichment\LmsMapowanieDbClient;
use App\Libraries\Enrichment\LmsMapowanieSerwis;
use App\Models\EnrichmentLmsModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Pamięć awarii LMS w żądaniach WWW.
 *
 * @internal
 */
final class LmsMapowanieAwariaTest extends CIUnitTestCase
{
    /** @var list<?array<string,mixed>> */
    private array $odpowiedzi = [];

    private int $zapytania = 0;

    protected function setUp(): void
    {
        parent::setUp();
        cache()->clean();
    }

    private function serwis(bool $www, ?LmsMapowanieDbClient $db = null): LmsMapowanieSerwis
    {
        $http = $db !== null ? new LmsMapowanieClient() : new LmsMapowanieClient(
            'https://lms.example.test',
            'tok',
            'api.php',
            60,
            true,
            function (): array {
                $this->zapytania++;

                return array_shift($this->odpowiedzi);
            },
        );
        $model = $this->createStub(EnrichmentLmsModel::class);
        $model->method('znajdzPoIp')->willReturn(null);

        return new LmsMapowanieSerwis($http, $db ?? new LmsMapowanieDbClient(), $model, 86400, '', '', $www);
    }

    /** @return array<string,mixed> */
    private function odpowiedz(bool $ok, bool $niedostepny = false): array
    {
        return [
            'ok'          => $ok,
            'http_code'   => $ok ? 200 : ($niedostepny ? 0 : 500),
            'data'        => $ok ? ['items' => []] : null,
            'error'       => $ok ? '' : 'awaria testowa',
            'raw_body'    => '',
            'niedostepny' => $niedostepny,
        ];
    }

    public function testPoTimeoucieInneIpNiePytaLms(): void
    {
        $this->odpowiedzi = [$this->odpowiedz(false, true)];

        $pierwsze = $this->serwis(true)->sprawdz('198.51.100.1');
        $drugie   = $this->serwis(true)->sprawdz('198.51.100.2');

        $this->assertSame(1, $this->zapytania);
        $this->assertFalse($drugie['ok']);
        $this->assertSame($pierwsze['blad'], $drugie['blad']);
        $this->assertSame('api', $drugie['tryb']);
    }

    public function testOdswiezeniePytaIUdaneZapytanieKasujeStan(): void
    {
        $this->odpowiedzi = [$this->odpowiedz(false, true), $this->odpowiedz(true), $this->odpowiedz(true)];
        $this->serwis(true)->sprawdz('198.51.100.1');

        $this->assertTrue($this->serwis(true)->sprawdz('198.51.100.1', true)['ok']);
        $this->assertTrue($this->serwis(true)->sprawdz('198.51.100.2')['ok']);
        $this->assertSame(3, $this->zapytania);
    }

    public function testBladInnyNizNiedostepnoscNieBlokuje(): void
    {
        $this->odpowiedzi = [$this->odpowiedz(false), $this->odpowiedz(true)];
        $this->serwis(true)->sprawdz('198.51.100.1');

        $this->assertTrue($this->serwis(true)->sprawdz('198.51.100.2')['ok']);
    }

    public function testCliNieCzytaINieZapisujeStanu(): void
    {
        $this->odpowiedzi = [$this->odpowiedz(false, true), $this->odpowiedz(false, true), $this->odpowiedz(true)];
        $this->serwis(false)->sprawdz('198.51.100.1');
        $this->assertNull(cache('mcs_lms_awaria'));

        $this->serwis(true)->sprawdz('198.51.100.1');
        $this->assertTrue($this->serwis(false)->sprawdz('198.51.100.2')['ok']);
        $this->assertSame(3, $this->zapytania);
        $this->assertNull(cache('mcs_lms_awaria'));
    }

    public function testOdmowaPolaczeniaZBazaZapamietana(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('brak pdo_pgsql');
        }
        // Port 1 na pętli zwrotnej: natychmiastowa odmowa, bez zewnętrznej sieci.
        $db = new LmsMapowanieDbClient('pgsql:host=127.0.0.1;port=1;dbname=lms', 'x', 'x');

        $pierwsze = $this->serwis(true, $db)->sprawdz('198.51.100.1');
        $drugie   = $this->serwis(true, $db)->sprawdz('198.51.100.2');

        $this->assertFalse($pierwsze['ok']);
        $this->assertSame('db', $drugie['tryb']);
        $this->assertSame($pierwsze['blad'], $drugie['blad']);
    }

    public function testKtoreBledyBazyToNiedostepnosc(): void
    {
        $blad = static function (string $sqlstate): PDOException {
            $e            = new PDOException('x');
            $e->errorInfo = [$sqlstate, 7, 'x'];

            return $e;
        };

        $this->assertTrue(LmsMapowanieDbClient::niedostepnosc($blad('57014'))); // statement_timeout
        $this->assertTrue(LmsMapowanieDbClient::niedostepnosc($blad('08006')));
        $this->assertFalse(LmsMapowanieDbClient::niedostepnosc($blad('42P01'))); // brak widoku
        $this->assertFalse(LmsMapowanieDbClient::niedostepnosc(new RuntimeException('x')));
    }
}
