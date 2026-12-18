<?php

use App\Libraries\Enrichment\SprawdzPomiarySerwis;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SprawdzPomiaryDashboardViewTest extends CIUnitTestCase
{
    public function testWidokRenderujeKpiTabeleIRaport(): void
    {
        $html = view('dashboard/pomiary', [
            'title'      => 'Pomiary klientów — MCS',
            'navAktywny' => 'pomiary',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'filtry'     => ['okno' => 30, 'ip' => '', 'tylko_slabe' => false],
            'kpi'        => [
                'okno_dni'         => 30,
                'liczba_pomiarow'  => 2,
                'liczba_ip'        => 2,
                'liczba_ok'        => 1,
                'liczba_slabe'     => 1,
                'liczba_bez_planu' => 0,
                'mediana_down'     => 150.5,
                'mediana_up'       => 30.0,
            ],
            'lista'      => [
                [
                    'zrodlo_id'    => 2,
                    'zmierzono_at' => '2026-12-18 10:00:00+00:00',
                    'ip'           => '203.0.113.11',
                    'down_mbps'    => 12.0,
                    'up_mbps'      => 5.0,
                    'plan'         => '300/50',
                    'pct_down'     => 4,
                    'pct_up'       => 10,
                    'ok'           => 0,
                    'env_conn'     => 'wifi',
                    'report_id'    => null,
                    'abonent'      => null,
                    'komputer'     => null,
                    'customer_id'  => null,
                ],
                [
                    'zrodlo_id'    => 1,
                    'zmierzono_at' => '2026-12-18 09:00:00+00:00',
                    'ip'           => '203.0.113.10',
                    'down_mbps'    => 289.0,
                    'up_mbps'      => 55.0,
                    'plan'         => '300/50',
                    'pct_down'     => 96,
                    'pct_up'       => 100,
                    'ok'           => 1,
                    'env_conn'     => 'cable',
                    'report_id'    => 'ab12cd34ef56ab78cd90ef12ab34cd56',
                    'abonent'      => 'Jan Kowalski',
                    'komputer'     => 'komp-1',
                    'customer_id'  => 555,
                ],
            ],
            'raportUrl'  => 'https://sprawdz.example.net/',
        ]);

        $this->assertStringContainsString('Pomiary klientów', $html);
        $this->assertStringContainsString('dashboard/pomiary', $html);
        $this->assertStringContainsString('name="okno"', $html);
        $this->assertStringContainsString('name="ip"', $html);
        $this->assertStringContainsString('name="tylko_slabe"', $html);
        $this->assertStringContainsString('aria-label="Zastosuj filtry"', $html);
        $this->assertStringContainsString('203.0.113.10', $html);
        $this->assertStringContainsString('ip/203.0.113.10', $html);
        $this->assertStringContainsString('Jan Kowalski', $html);
        $this->assertStringContainsString('komp-1', $html);
        $this->assertStringContainsString('Słabo', $html);
        $this->assertStringContainsString('>OK<', $html);
        $this->assertStringContainsString('wifi', $html);
        $this->assertStringContainsString('cable', $html);
        $this->assertStringContainsString('raport=ab12cd34ef56ab78cd90ef12ab34cd56', $html);
        $this->assertStringContainsString('https://sprawdz.example.net/?raport=', $html);
        $this->assertStringContainsString('96%', $html);
    }

    public function testWidokPustyStanZInstrukcjaKonfiguracji(): void
    {
        $html = view('dashboard/pomiary', [
            'title'      => 'Pomiary klientów — MCS',
            'navAktywny' => 'pomiary',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'filtry'     => SprawdzPomiarySerwis::parsujFiltry([]),
            'kpi'        => [
                'okno_dni'         => 30,
                'liczba_pomiarow'  => 0,
                'liczba_ip'        => 0,
                'liczba_ok'        => 0,
                'liczba_slabe'     => 0,
                'liczba_bez_planu' => 0,
                'mediana_down'     => null,
                'mediana_up'       => null,
            ],
            'lista'      => [],
            'raportUrl'  => '',
        ]);

        $this->assertStringContainsString('Brak pomiarów', $html);
        $this->assertStringContainsString('Pomiary klientów → Połączenie', $html);
        $this->assertStringContainsString('30 dni', $html);
    }

    public function testWidokEscapujeXssWAbonencie(): void
    {
        $html = view('dashboard/pomiary', [
            'title'      => 'Pomiary klientów — MCS',
            'navAktywny' => 'pomiary',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'filtry'     => ['okno' => 7, 'ip' => '', 'tylko_slabe' => true],
            'kpi'        => [
                'okno_dni'         => 7,
                'liczba_pomiarow'  => 1,
                'liczba_ip'        => 1,
                'liczba_ok'        => 0,
                'liczba_slabe'     => 1,
                'liczba_bez_planu' => 0,
                'mediana_down'     => 10.0,
                'mediana_up'       => 5.0,
            ],
            'lista'      => [
                [
                    'zrodlo_id'    => 9,
                    'zmierzono_at' => '2026-12-18 10:00:00+00:00',
                    'ip'           => '203.0.113.66',
                    'down_mbps'    => 10.0,
                    'up_mbps'      => 5.0,
                    'plan'         => null,
                    'pct_down'     => null,
                    'pct_up'       => null,
                    'ok'           => null,
                    'env_conn'     => 'wifi',
                    'report_id'    => null,
                    'abonent'      => '<script>alert(1)</script>',
                    'komputer'     => null,
                    'customer_id'  => null,
                ],
            ],
            'raportUrl'  => '',
        ]);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('bez planu', $html);
        $this->assertStringContainsString('id="filtr-tylko-slabe"', $html);
        $this->assertStringContainsString('checked', $html);
    }

    public function testWidokRenderujeSekcjeStatystyk(): void
    {
        $html = view('dashboard/pomiary', [
            'title'      => 'Pomiary klientów — MCS',
            'navAktywny' => 'pomiary',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'filtry'     => ['okno' => 30, 'ip' => '', 'tylko_slabe' => false],
            'kpi'        => [
                'okno_dni'         => 30,
                'liczba_pomiarow'  => 3,
                'liczba_ip'        => 3,
                'liczba_ok'       => 1,
                'liczba_slabe'    => 2,
                'liczba_bez_planu' => 0,
                'mediana_down'     => 100.0,
                'mediana_up'       => 20.0,
            ],
            'lista'      => [],
            'wgPolaczenia' => [
                ['env_conn' => 'cable', 'etykieta' => 'kabel', 'liczba' => 2, 'z_planem' => 2, 'slabe' => 1, 'pct_slabych' => 50.0, 'med_down' => 55.0, 'med_up' => 12.5],
                ['env_conn' => 'wifi', 'etykieta' => 'Wi-Fi', 'liczba' => 1, 'z_planem' => 1, 'slabe' => 1, 'pct_slabych' => 100.0, 'med_down' => 20.0, 'med_up' => 4.0],
            ],
            'trend'      => [
                ['tydzien' => '2026-W51', 'od' => '2026-12-14', 'liczba' => 0, 'z_planem' => 0, 'slabe' => 0, 'pct_slabych' => null, 'med_down' => null, 'med_up' => null],
                ['tydzien' => '2026-W52', 'od' => '2026-12-21', 'liczba' => 2, 'z_planem' => 2, 'slabe' => 1, 'pct_slabych' => 50.0, 'med_down' => 155.0, 'med_up' => 32.5],
            ],
            'slabeKablem' => [
                'sieci'    => [
                    ['netid' => 5, 'liczba' => 4, 'slabe' => 3, 'pct_slabych' => 75.0, 'klienci_slabi' => 2],
                    ['netid' => null, 'liczba' => 1, 'slabe' => 1, 'pct_slabych' => 100.0, 'klienci_slabi' => 1],
                ],
                'prefiksy' => [
                    ['prefiks' => '203.0.113.0/24', 'liczba' => 5, 'slabe' => 4, 'pct_slabych' => 80.0],
                ],
            ],
            'raportUrl'  => '',
        ]);

        $this->assertStringContainsString('Statystyki', $html);
        $this->assertStringContainsString('Wg rodzaju połączenia', $html);
        $this->assertStringContainsString('Trend tygodniowy', $html);
        $this->assertStringContainsString('Słabe pomiary kablem', $html);
        $this->assertStringContainsString('Wg sieci LMS', $html);
        $this->assertStringContainsString('Wg prefiksu', $html);
        // karta połączenia
        $this->assertStringContainsString('kabel', $html);
        $this->assertStringContainsString('Wi-Fi', $html);
        $this->assertStringContainsString('50,0%', $html);
        $this->assertStringContainsString('Wi-Fi zwykle obniża wynik', $html);
        // wykres SVG
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('role="img"', $html);
        $this->assertStringContainsString('aria-label="Trend tygodniowy', $html);
        $this->assertStringContainsString('2026-W52', $html);
        $this->assertStringContainsString('2026-12-21', $html);
        $this->assertStringContainsString('<title>', $html);
        $this->assertStringContainsString('Dane tygodniowe', $html);
        // słabe kablem
        $this->assertStringContainsString('sieć #5', $html);
        $this->assertStringContainsString('bez mapowania LMS', $html);
        $this->assertStringContainsString('203.0.113.0/24', $html);
        $this->assertStringContainsString('dashboard/pomiary?ip=203.0.113.', $html);
        $this->assertStringContainsString('75,0%', $html);
    }

    public function testWidokPoraDniaICzasReakcji(): void
    {
        $godziny = [];
        for ($h = 0; $h < 24; $h++) {
            $godziny[] = ['godzina' => $h, 'liczba' => 0, 'z_planem' => 0, 'slabe' => 0, 'pct_slabych' => null, 'med_down' => null, 'med_up' => null, 'med_wzrost_ms' => null];
        }
        $godziny[21] = ['godzina' => 21, 'liczba' => 4, 'z_planem' => 4, 'slabe' => 2, 'pct_slabych' => 50.0, 'med_down' => 120.0, 'med_up' => 30.0, 'med_wzrost_ms' => 64.5];
        $html = view('dashboard/pomiary', [
            'title'      => 'Pomiary klientów — MCS',
            'navAktywny' => 'pomiary',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'filtry'     => ['okno' => 30, 'ip' => '', 'tylko_slabe' => false],
            'kpi'        => ['okno_dni' => 30, 'liczba_pomiarow' => 1, 'liczba_ip' => 1, 'liczba_ok' => 1, 'liczba_slabe' => 0, 'liczba_bez_planu' => 0, 'mediana_down' => 280.0, 'mediana_up' => 300.0],
            'lista'      => [[
                'zmierzono_at' => '2026-12-18 10:00:00+00', 'ip' => '203.0.113.10', 'abonent' => null, 'komputer' => null,
                'down_mbps' => 280.0, 'up_mbps' => 300.0, 'plan' => '300/300', 'pct_down' => 93, 'pct_up' => 100, 'ok' => true,
                'env_conn' => 'cable', 'report_id' => null,
                'lat_idle_ms' => 4.4, 'lat_down_ms' => 38.0, 'lat_up_ms' => 12.6, 'jitter_ms' => 2.3, 'przerwy' => 3, 'proby' => 150,
            ]],
            'wgPolaczenia' => [],
            'trend'      => [],
            'wgGodziny'  => $godziny,
            'slabeKablem' => ['sieci' => [], 'prefiksy' => []],
            'raportUrl'  => '',
        ]);

        $this->assertStringContainsString('Pora dnia', $html);
        $this->assertStringContainsString('21:00–21:59', $html);
        $this->assertStringNotContainsString('03:00–03:59', $html); // godziny bez pomiarów pominięte w tabeli
        $this->assertMatchesRegularExpression('/text-danger fw-semibold">\\s*65\\s*</', $html);
        $this->assertStringContainsString('Reakcja ms', $html);
        $this->assertMatchesRegularExpression('#4\\s*/\\s*38\\s*/\\s*13#', $html);
        $this->assertStringContainsString('przerwy: 3', $html);
    }

    public function testWidokPustyStanStatystyk(): void
    {
        $html = view('dashboard/pomiary', [
            'title'      => 'Pomiary klientów — MCS',
            'navAktywny' => 'pomiary',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'filtry'     => SprawdzPomiarySerwis::parsujFiltry([]),
            'kpi'        => [
                'okno_dni'         => 30,
                'liczba_pomiarow'  => 0,
                'liczba_ip'        => 0,
                'liczba_ok'       => 0,
                'liczba_slabe'     => 0,
                'liczba_bez_planu' => 0,
                'mediana_down'     => null,
                'mediana_up'       => null,
            ],
            'lista'        => [],
            'wgPolaczenia' => [],
            'trend'        => [],
            'slabeKablem'  => ['sieci' => [], 'prefiksy' => []],
            'raportUrl'    => '',
        ]);

        $this->assertStringContainsString('Brak danych w tym okresie.', $html);
        $this->assertStringNotContainsString('<svg', $html);
    }

    public function testWidokEscapujeDaneStatystyk(): void
    {
        $html = view('dashboard/pomiary', [
            'title'      => 'Pomiary klientów — MCS',
            'navAktywny' => 'pomiary',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'filtry'     => ['okno' => 7, 'ip' => '', 'tylko_slabe' => false],
            'kpi'        => [
                'okno_dni'         => 7,
                'liczba_pomiarow'  => 1,
                'liczba_ip'        => 1,
                'liczba_ok'       => 0,
                'liczba_slabe'     => 1,
                'liczba_bez_planu' => 0,
                'mediana_down'     => 10.0,
                'mediana_up'       => 5.0,
            ],
            'lista'        => [],
            'wgPolaczenia' => [
                ['env_conn' => 'nieznane', 'etykieta' => '<script>alert(1)</script>', 'liczba' => 1, 'z_planem' => 1, 'slabe' => 1, 'pct_slabych' => 100.0, 'med_down' => 10.0, 'med_up' => 5.0],
            ],
            'trend'        => [
                ['tydzien' => '<b>W52</b>', 'od' => '2026-12-21', 'liczba' => 1, 'z_planem' => 1, 'slabe' => 1, 'pct_slabych' => 100.0, 'med_down' => 10.0, 'med_up' => 5.0],
            ],
            'slabeKablem'  => [
                'sieci'    => [],
                'prefiksy' => [
                    ['prefiks' => '203.0.113.0/24<script>', 'liczba' => 1, 'slabe' => 1, 'pct_slabych' => 100.0],
                ],
            ],
            'raportUrl'    => '',
        ]);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<b>W52</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;W52&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('203.0.113.0/24<script>', $html);
        $this->assertStringContainsString('203.0.113.0/24&lt;script&gt;', $html);
    }
}
