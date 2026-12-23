<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Link do panelu GenieACS pochodzi z `.env` (`mcs.genieacs.uiUrl`); dane list Tor/VPN nie trafiają do innerHTML.
 *
 * @internal
 */
final class GenieacsWidokTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['mcs.genieacs.uiUrl']);
        parent::tearDown();
    }

    private function widok(string $uiUrl): string
    {
        $_SERVER['mcs.genieacs.uiUrl'] = $uiUrl;

        return view('dashboard/genieacs', [
            'title' => 'T', 'navAktywny' => 'genieacs', 'email' => 'a@example.net', 'rola' => 'operator',
            'trafienia' => [['external_ip' => null, 'device_id' => 'AA-B "x"/1', 'cve' => 'CVE-2026-1']],
        ], ['saveData' => false]);
    }

    public function testLinkZEnv(): void
    {
        $html = $this->widok('https://acs.example.net:3000/');

        $this->assertStringContainsString('href="https://acs.example.net:3000/#!/devices/AA-B%20%22x%22%2F1"', $html);
        $this->assertStringNotContainsString('alfa-system.net', $html);
    }

    public function testBezAdresuSamNumerUrzadzenia(): void
    {
        $html = $this->widok('');

        $this->assertStringNotContainsString('/#!/devices/', $html);
        $this->assertStringContainsString('AA-B &quot;x&quot;/1', $html);
    }

    public function testSchematInnyNizHttpNieDajeLinku(): void
    {
        $this->assertStringNotContainsString('javascript:', $this->widok('javascript:alert(1)'));
    }

    public function testTrafieniaTorVpnBezInnerHtml(): void
    {
        $js = (string) file_get_contents(APPPATH . 'Views/ip/show.php');

        $this->assertStringNotContainsString('te.innerHTML', $js);
        $this->assertStringContainsString('span.textContent = [t.kategoria, t.cidr]', $js);
    }
}
