<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ZdrowieAsViewTest extends CIUnitTestCase
{
    public function testWidokRenderujeAgregatIOsie(): void
    {
        $html = view('dashboard/zdrowie_as', [
            'title'      => 'Zdrowie AS — MCS',
            'navAktywny' => 'zdrowie-as',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'blad'       => null,
            'agregat'    => [
                'krytyczne'   => 1,
                'uwaga'       => 2,
                'ok'          => 3,
                'brak_danych' => 0,
            ],
            'osie' => [
                [
                    'id'       => 'rpki',
                    'etykieta' => 'RPKI/ROA',
                    'status'   => 'krytyczne',
                    'problemy' => 5,
                    'wynik_at' => '2026-12-01 10:00:00+00',
                    'link'     => 'http://example.test/dashboard/rpki',
                    'msg'      => '',
                ],
                [
                    'id'       => 'ptr_check',
                    'etykieta' => 'PTR / reverse DNS',
                    'status'   => 'ok',
                    'problemy' => 0,
                    'wynik_at' => '2026-12-01 11:00:00+00',
                    'link'     => 'http://example.test/dashboard/ptr',
                    'msg'      => '',
                ],
            ],
        ]);

        $this->assertStringContainsString('Zdrowie AS', $html);
        $this->assertStringContainsString('RPKI/ROA', $html);
        $this->assertStringContainsString('Krytyczne', $html);
        $this->assertStringContainsString('Szczegóły', $html);
        $this->assertStringContainsString('dashboard/rpki', $html);
        $this->assertStringContainsString('text-bg-danger', $html);
        $this->assertStringContainsString('text-bg-success', $html);
    }

    public function testPustaListaPokazujeKomunikat(): void
    {
        $html = view('dashboard/zdrowie_as', [
            'title'      => 'Zdrowie AS — MCS',
            'navAktywny' => 'zdrowie-as',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'blad'       => null,
            'agregat'    => ['krytyczne' => 0, 'uwaga' => 0, 'ok' => 0, 'brak_danych' => 0],
            'osie'       => [],
        ]);

        $this->assertStringContainsString('Brak widocznych osi', $html);
    }

    public function testMsgJestEscapowany(): void
    {
        $html = view('dashboard/zdrowie_as', [
            'title'      => 'Zdrowie AS — MCS',
            'navAktywny' => 'zdrowie-as',
            'email'      => 'op@example.com',
            'rola'       => 'operator',
            'flashBlad'  => null,
            'flashOk'    => null,
            'blad'       => null,
            'agregat'    => ['krytyczne' => 0, 'uwaga' => 0, 'ok' => 0, 'brak_danych' => 1],
            'osie'       => [
                [
                    'id'       => 'ioda',
                    'etykieta' => 'IODA',
                    'status'   => 'brak_danych',
                    'problemy' => 0,
                    'wynik_at' => null,
                    'link'     => '/dashboard/ioda',
                    'msg'      => '<script>x</script>',
                ],
            ],
        ]);

        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }
}
