<?php

use App\Libraries\ProblemyIp;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class ProblemyIpTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    protected function setUp(): void
    {
        parent::setUp();
        helper('url');

        foreach (['mcs_obserwacje', 'mcs_incydenty'] as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }

        $inc = $this->db->prefixTable('mcs_incydenty');
        $obs = $this->db->prefixTable('mcs_obserwacje');

        $this->db->query(
            "CREATE TABLE {$inc} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                zrodlo VARCHAR(50) NOT NULL,
                klucz_dedupu VARCHAR(255) NOT NULL,
                podmiot_typ VARCHAR(20) NOT NULL DEFAULT 'ip',
                podmiot VARCHAR(255) NOT NULL,
                pierwsze_widziane TEXT NOT NULL,
                ostatnio_widziane TEXT NOT NULL,
                waga VARCHAR(20) NOT NULL,
                kategoria VARCHAR(100) NOT NULL,
                tytul VARCHAR(255) NOT NULL,
                port INTEGER NULL,
                protokol VARCHAR(20) NULL,
                ukryty_w_ui BOOLEAN NOT NULL DEFAULT 0
            )",
        );
        $this->db->query(
            "CREATE TABLE {$obs} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                incydent_id INTEGER NOT NULL,
                import_id INTEGER NULL,
                zaobserwowano_at TEXT NOT NULL,
                payload_json TEXT NULL,
                id_w_zrodle TEXT NULL
            )",
        );
    }

    protected function tearDown(): void
    {
        foreach (['mcs_obserwacje', 'mcs_incydenty'] as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        parent::tearDown();
    }

    public function testGrupujeIdentyczneTytulPortZrodlo(): void
    {
        $incydenty = [
            [
                'id'                => 1,
                'zrodlo'            => 'cert_n6',
                'waga'              => 'high',
                'kategoria'         => 'vulnerability',
                'tytul'             => 'CERT N6 — vulnerable: ftp, clear text pass',
                'port'              => 21,
                'protokol'          => 'tcp',
                'pierwsze_widziane' => '2026-09-01 10:00:00',
                'ostatnio_widziane' => '2026-09-10 10:00:00',
            ],
            [
                'id'                => 2,
                'zrodlo'            => 'cert_n6',
                'waga'              => 'medium',
                'kategoria'         => 'vulnerability',
                'tytul'             => 'CERT N6 — vulnerable: ftp, clear text pass',
                'port'              => 21,
                'protokol'          => 'tcp',
                'pierwsze_widziane' => '2026-09-05 10:00:00',
                'ostatnio_widziane' => '2026-09-12 10:00:00',
            ],
            [
                'id'                => 3,
                'zrodlo'            => 'shadowserver',
                'waga'              => 'low',
                'kategoria'         => 'exposure',
                'tytul'             => 'Shadowserver — open',
                'port'              => 22,
                'protokol'          => 'tcp',
                'pierwsze_widziane' => '2026-09-11 10:00:00',
                'ostatnio_widziane' => '2026-09-11 10:00:00',
            ],
        ];

        $svc = new ProblemyIp($this->db);
        $out = $svc->zbuduj('64.46.124.39', $incydenty);

        $this->assertSame(2, $out['status']['liczba_problemow']);
        $this->assertSame('high', $out['status']['max_waga']);
        $this->assertCount(2, $out['problemy']);
        $this->assertSame(2, $out['problemy'][0]['liczba_zdarzen']);
        $this->assertSame('high', $out['problemy'][0]['waga']);
        $this->assertSame('2026-09-12 10:00:00', $out['problemy'][0]['ostatnio_widziane']);
        $this->assertCount(14, $out['problemy'][0]['timeline']);
        $this->assertStringContainsString(
            'CERT N6 — vulnerable: ftp, clear text pass',
            $out['status']['top_tytuly'][0] ?? '',
        );
    }

    public function testKluczGrupyRoznoport(): void
    {
        $svc = new ProblemyIp($this->db);
        $a   = $svc->kluczGrupy([
            'zrodlo' => 'cert_n6', 'tytul' => 'x', 'port' => 21, 'protokol' => 'tcp',
        ]);
        $b = $svc->kluczGrupy([
            'zrodlo' => 'cert_n6', 'tytul' => 'x', 'port' => 22, 'protokol' => 'tcp',
        ]);
        $this->assertNotSame($a, $b);
    }

    public function testStronicowanieNieZmieniaStatusuAniKolejnosci(): void
    {
        $incydenty = [];
        for ($i = 1; $i <= 120; $i++) {
            // Najgorszy problem ma id 120; SQL dałby go pierwszego, biblioteka sortuje sama.
            $incydenty[] = $this->incydent($i, 'Problem ' . $i, $i === 7 ? 'critical' : 'low');
        }

        $lib    = new ProblemyIp($this->db);
        $klucze = [];
        foreach ([1, 2, 3] as $nr) {
            $wynik = $lib->zbuduj('198.51.100.10', $incydenty, (string) $nr);
            $this->assertSame(120, $wynik['status']['liczba_problemow']);
            $this->assertSame('critical', $wynik['status']['max_waga']);
            $this->assertSame(['numer' => $nr, 'naStrone' => 50, 'total' => 120, 'wybrany' => ''], $wynik['strona']);
            $klucze = array_merge($klucze, array_column($wynik['problemy'], 'klucz'));
        }
        $this->assertCount(120, $klucze);
        $this->assertCount(120, array_unique($klucze));
        $this->assertSame('Problem 7', $lib->zbuduj('198.51.100.10', $incydenty)['problemy'][0]['tytul']);
        $this->assertCount(50, $lib->zbuduj('198.51.100.10', $incydenty, 2)['problemy']);

        // Kolejność wejścia (remisy z SQL) nie może przesuwać pozycji między stronami.
        $odwrotnie = $lib->zbuduj('198.51.100.10', array_reverse($incydenty), 2);
        $this->assertSame(array_slice($klucze, 50, 50), array_column($odwrotnie['problemy'], 'klucz'));
    }

    public function testStronaSpozaZakresuINieliczbowa(): void
    {
        $incydenty = [];
        for ($i = 1; $i <= 60; $i++) {
            $incydenty[] = $this->incydent($i, 'Problem ' . $i);
        }
        $lib = new ProblemyIp($this->db);

        foreach (['999' => 2, '0' => 1, '-3' => 1, 'abc' => 1, '' => 1] as $wejscie => $oczekiwana) {
            $wynik = $lib->zbuduj('198.51.100.10', $incydenty, (string) $wejscie);
            $this->assertSame($oczekiwana, $wynik['strona']['numer'], 'page=' . $wejscie);
            $this->assertCount($oczekiwana === 1 ? 50 : 10, $wynik['problemy']);
        }
        $this->assertSame(1, $lib->zbuduj('198.51.100.10', $incydenty, null)['strona']['numer']);
        $this->assertSame(1, $lib->zbuduj('198.51.100.10', $incydenty, ['2'])['strona']['numer']);
    }

    public function testDuzyProblemMaLimitZdarzenIPelnaListePoWyborze(): void
    {
        $incydenty = [];
        for ($i = 1; $i <= 130; $i++) {
            $incydenty[] = $this->incydent($i, 'Jeden');
        }
        $incydenty[] = $this->incydent(131, 'Drugi');
        $lib = new ProblemyIp($this->db);

        $lista = $lib->zbuduj('198.51.100.10', $incydenty);
        $jeden = array_values(array_filter($lista['problemy'], static fn (array $p): bool => $p['tytul'] === 'Jeden'))[0];
        $this->assertSame(130, $jeden['liczba_zdarzen']);
        $this->assertCount(50, $jeden['czlonkowie']);
        $this->assertSame(2, $lista['status']['liczba_problemow']);

        $ids = [];
        foreach ([1, 2, 3] as $nr) {
            $wynik = $lib->zbuduj('198.51.100.10', $incydenty, $nr, md5($jeden['klucz']));
            $this->assertSame(130, $wynik['strona']['total']);
            $this->assertSame(2, $wynik['status']['liczba_problemow']);
            $this->assertCount(1, $wynik['problemy']);
            $ids = array_merge($ids, array_column($wynik['problemy'][0]['czlonkowie'], 'id'));
        }
        sort($ids);
        $this->assertSame(range(1, 130), $ids);

        $this->assertSame('', $lib->zbuduj('198.51.100.10', $incydenty, 1, 'nie-ma-takiego')['strona']['wybrany']);
    }

    /**
     * @return array<string, mixed>
     */
    private function incydent(int $id, string $tytul, string $waga = 'low'): array
    {
        return [
            'id'                => $id,
            'zrodlo'            => 'cert_n6',
            'waga'              => $waga,
            'kategoria'         => 'vulnerability',
            'tytul'             => $tytul,
            'port'              => 21,
            'protokol'          => 'tcp',
            'pierwsze_widziane' => '2026-09-01 10:00:00',
            'ostatnio_widziane' => '2026-09-10 10:00:00',
        ];
    }
}
