<?php

use App\Libraries\ZdrowieAs;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ZdrowieAsTest extends CIUnitTestCase
{
    private function teraz(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-01 12:00:00', new DateTimeZone('UTC'));
    }

    /**
     * @param array<string, array{problemy: int, wynik_at: ?string, wylaczone?: bool, msg?: string}> $osie
     */
    private function zCzytnikami(array $osie): ZdrowieAs
    {
        $czytniki = [];
        foreach ($osie as $id => $dane) {
            $czytniki[$id] = static fn (): array => $dane;
        }

        return new ZdrowieAs($czytniki);
    }

    public function testProgiRpki(): void
    {
        $swieze = '2026-12-01 11:00:00+00';

        $ok = $this->zCzytnikami(['rpki' => ['problemy' => 0, 'wynik_at' => $swieze]])->ocen($this->teraz());
        $this->assertSame('ok', $ok['osie'][0]['status']);

        $uwaga = $this->zCzytnikami(['rpki' => ['problemy' => 2, 'wynik_at' => $swieze]])->ocen($this->teraz());
        $this->assertSame('uwaga', $uwaga['osie'][0]['status']);

        $kryt = $this->zCzytnikami(['rpki' => ['problemy' => 3, 'wynik_at' => $swieze]])->ocen($this->teraz());
        $this->assertSame('krytyczne', $kryt['osie'][0]['status']);
    }

    public function testStalePrzyZerzeProblemowToBrakDanych(): void
    {
        $wynik = $this->zCzytnikami([
            'ptr_check' => ['problemy' => 0, 'wynik_at' => '2026-11-28 12:00:00+00'],
        ])->ocen($this->teraz());

        $this->assertSame('brak_danych', $wynik['osie'][0]['status']);
        $this->assertStringContainsString('48', $wynik['osie'][0]['msg']);
    }

    public function testStaleNieObnizaGdySaProblemy(): void
    {
        $wynik = $this->zCzytnikami([
            'ptr_check' => ['problemy' => 60, 'wynik_at' => '2026-11-28 12:00:00+00'],
        ])->ocen($this->teraz());

        $this->assertSame('krytyczne', $wynik['osie'][0]['status']);
    }

    public function testBrakWynikAtToBrakDanych(): void
    {
        $wynik = $this->zCzytnikami([
            'ioda' => ['problemy' => 0, 'wynik_at' => null],
        ])->ocen($this->teraz());

        $this->assertSame('brak_danych', $wynik['osie'][0]['status']);
    }

    public function testWylaczoneNieWchodziDoAgregatu(): void
    {
        $wynik = $this->zCzytnikami([
            'rpki' => ['problemy' => 0, 'wynik_at' => '2026-12-01 11:00:00+00'],
            'ioda' => ['problemy' => 5, 'wynik_at' => '2026-12-01 11:00:00+00', 'wylaczone' => true],
        ])->ocen($this->teraz());

        $this->assertSame(1, $wynik['agregat']['ok']);
        $this->assertSame(0, $wynik['agregat']['krytyczne']);
        $this->assertCount(1, $wynik['osie']);
        $this->assertSame('rpki', $wynik['osie'][0]['id']);
    }

    public function testAgregatLiczyStatusy(): void
    {
        $swieze = '2026-12-01 11:00:00+00';
        $wynik  = $this->zCzytnikami([
            'rpki'       => ['problemy' => 0, 'wynik_at' => $swieze],
            'ripe_audit' => ['problemy' => 1, 'wynik_at' => $swieze], // ≥medium; 1 → uwaga
            'siec_skan'  => ['problemy' => 20, 'wynik_at' => $swieze],
            'ioda'       => ['problemy' => 0, 'wynik_at' => null],
        ])->ocen($this->teraz());

        $this->assertSame([
            'krytyczne'   => 1,
            'uwaga'       => 1,
            'ok'          => 1,
            'brak_danych' => 1,
        ], $wynik['agregat']);
    }

    public function testBladCzytnikaIzolujeOs(): void
    {
        $czytniki = [
            'rpki' => static fn (): array => [
                'problemy'  => 0,
                'wynik_at'  => '2026-12-01 11:00:00+00',
            ],
            'ptr_check' => static function (): array {
                throw new RuntimeException('db down');
            },
        ];

        $wynik = (new ZdrowieAs($czytniki))->ocen($this->teraz());
        $mapa  = [];
        foreach ($wynik['osie'] as $os) {
            $mapa[$os['id']] = $os;
        }

        $this->assertSame('ok', $mapa['rpki']['status']);
        $this->assertSame('brak_danych', $mapa['ptr_check']['status']);
        $this->assertStringContainsString('db down', $mapa['ptr_check']['msg']);
        $this->assertSame(1, $wynik['agregat']['ok']);
        $this->assertSame(1, $wynik['agregat']['brak_danych']);
    }

    public function testOsiMajaLinkIEtykiete(): void
    {
        $wynik = $this->zCzytnikami([
            'genieacs_cve' => ['problemy' => 1, 'wynik_at' => '2026-12-01 11:00:00+00'],
        ])->ocen($this->teraz());

        $this->assertSame('genieacs_cve', $wynik['osie'][0]['id']);
        $this->assertNotSame('', $wynik['osie'][0]['etykieta']);
        $this->assertStringContainsString('genieacs', $wynik['osie'][0]['link']);
        $this->assertSame(1, $wynik['osie'][0]['problemy']);
    }

    public function testStatusZLicznikaPublicznyHelper(): void
    {
        $this->assertSame('ok', ZdrowieAs::statusZLicznika(0, 1, 3));
        $this->assertSame('uwaga', ZdrowieAs::statusZLicznika(2, 1, 3));
        $this->assertSame('krytyczne', ZdrowieAs::statusZLicznika(3, 1, 3));
    }

    public function testSpamhausJednoTrafienieToKrytyczne(): void
    {
        $wynik = $this->zCzytnikami([
            'spamhaus' => ['problemy' => 1, 'wynik_at' => '2026-12-01 11:00:00+00'],
        ])->ocen($this->teraz());

        $this->assertSame('krytyczne', $wynik['osie'][0]['status']);
        $this->assertStringContainsString('spamhaus', $wynik['osie'][0]['link']);
    }

    public function testBrakOsiSpeedtestWMeta(): void
    {
        $ref  = new ReflectionClass(ZdrowieAs::class);
        $meta = $ref->getConstant('META');
        $this->assertIsArray($meta);
        $this->assertArrayNotHasKey('speedtest', $meta);
        $this->assertArrayHasKey('spamhaus', $meta);
        $this->assertArrayHasKey('threatfox', $meta);
        $this->assertArrayHasKey('spoofer', $meta);
    }

    public function testSpooferLiczyTylkoNajnowszyWynikPerPrefiks(): void
    {
        // Historyczne received na tym samym /24 nie liczą się, gdy nowszy wynik jest blocked/rewritten.
        $wiersze = [
            ['prefix' => '91.231.70.0/24', 'ip_wersja' => 'v4', 'routedspoof' => 'received', 'zaobserwowano_at' => '2018-11-23 21:09:19'],
            ['prefix' => '91.231.70.0/24', 'ip_wersja' => 'v4', 'routedspoof' => 'received', 'zaobserwowano_at' => '2026-07-10 09:06:00'],
            ['prefix' => '91.231.70.0/24', 'ip_wersja' => 'v4', 'routedspoof' => 'blocked', 'zaobserwowano_at' => '2026-07-10 09:31:00'],
            ['prefix' => '91.231.70.0/24', 'ip_wersja' => 'v4', 'routedspoof' => 'rewritten', 'zaobserwowano_at' => '2026-11-12 12:00:00'],
            ['prefix' => '176.97.30.0/24', 'ip_wersja' => 'v4', 'routedspoof' => 'blocked', 'zaobserwowano_at' => '2026-10-01 00:00:00'],
        ];

        $ocena = ZdrowieAs::ocenaSpooferZWierszy($wiersze);
        $this->assertSame(0, $ocena['problemy']);
        $this->assertSame('2026-11-12 12:00:00', $ocena['wynik_at']);
        $this->assertStringContainsString('received', $ocena['msg']);
    }

    public function testSpooferNajnowszyReceivedToProblem(): void
    {
        $wiersze = [
            ['prefix' => '91.231.70.0/24', 'ip_wersja' => 'v4', 'routedspoof' => 'blocked', 'zaobserwowano_at' => '2026-01-01 00:00:00'],
            ['prefix' => '91.231.70.0/24', 'ip_wersja' => 'v4', 'routedspoof' => 'received', 'zaobserwowano_at' => '2026-11-01 00:00:00'],
            ['prefix' => '5.253.230.0/24', 'ip_wersja' => 'v4', 'routedspoof' => 'received', 'zaobserwowano_at' => '2026-11-02 00:00:00'],
        ];

        $ocena = ZdrowieAs::ocenaSpooferZWierszy($wiersze);
        $this->assertSame(2, $ocena['problemy']);
    }

    public function testRipePustyDescrNieLiczySieDoZdrowia(): void
    {
        $obiekty = [
            ['problem' => true, 'problem_opis' => 'pusty descr'],
            ['problem' => true, 'problem_opis' => 'pusty descr'],
            ['problem' => true, 'problem_opis' => 'pusty descr'],
            ['problem' => true, 'problem_opis' => 'pusty descr'],
            ['problem' => true, 'problem_opis' => 'pusty descr'],
            ['problem' => true, 'problem_opis' => 'pusty descr'],
            ['problem' => true, 'problem_opis' => 'brak ROA (unknown)'],
            ['problem' => false, 'problem_opis' => ''],
        ];

        $ocena = ZdrowieAs::ocenaRipeZObiektow($obiekty);
        $this->assertSame(1, $ocena['problemy']);
        $this->assertStringContainsString('pominięto', $ocena['msg']);
        $this->assertStringContainsString('6', $ocena['msg']);
    }

    public function testRipeAbuseIInvalidSaIstotne(): void
    {
        $ocena = ZdrowieAs::ocenaRipeZObiektow([
            ['problem' => true, 'problem_opis' => 'brak abuse-c'],
            ['problem' => true, 'problem_opis' => 'RPKI invalid (ROA nie pokrywa ogłoszenia)'],
            ['problem' => true, 'problem_opis' => 'pusty descr'],
        ]);
        $this->assertSame(2, $ocena['problemy']);
    }

    public function testRipeSamePusteDescrToZero(): void
    {
        $ocena = ZdrowieAs::ocenaRipeZObiektow([
            ['problem' => true, 'problem_opis' => 'pusty descr'],
            ['problem' => true, 'problem_opis' => 'pusty descr'],
        ]);
        $this->assertSame(0, $ocena['problemy']);
    }

    public function testRipeObcyRoutePozaCidramiAsNieLiczySie(): void
    {
        $cidry = ['91.231.70.0/23', '2a0f:1700::/29'];
        $ocena = ZdrowieAs::ocenaRipeZObiektow([
            ['typ' => 'route', 'klucz' => '2a10:f781:10:a9e3::/64', 'problem' => true, 'problem_opis' => 'brak ROA (unknown)'],
            ['typ' => 'inetnum', 'klucz' => '10.0.0.0 - 10.0.0.255', 'problem' => true, 'problem_opis' => 'brak abuse-c'],
            ['typ' => 'route', 'klucz' => '2a0f:1700:5::/48', 'problem' => true, 'problem_opis' => 'brak ROA (unknown)'],
            ['typ' => 'inetnum', 'klucz' => '91.231.70.0 - 91.231.71.255', 'problem' => true, 'problem_opis' => 'brak abuse-c'],
            ['typ' => 'aut-num', 'klucz' => 'AS198050', 'problem' => true, 'problem_opis' => 'brak abuse-c'],
        ], $cidry);

        $this->assertSame(3, $ocena['problemy']);
        $this->assertStringContainsString('poza prefiksami AS=2', $ocena['msg']);
    }

    public function testRipeBezCidrowNieFiltruje(): void
    {
        $ocena = ZdrowieAs::ocenaRipeZObiektow([
            ['typ' => 'route', 'klucz' => '2a10:f781:10:a9e3::/64', 'problem' => true, 'problem_opis' => 'brak ROA (unknown)'],
        ], []);
        $this->assertSame(1, $ocena['problemy']);
    }
}
