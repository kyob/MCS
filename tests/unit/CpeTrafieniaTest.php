<?php

use App\Libraries\CpeTrafienia;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Karta IP: podatne CPE z producentem z inwentarza urządzeń (LEFT JOIN),
 * nie z mcs_genieacs_cve_trafienia (tam kolumny producent nie ma).
 *
 * @internal
 */
final class CpeTrafieniaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    protected function setUp(): void
    {
        parent::setUp();

        $trafienia   = $this->db->prefixTable('mcs_genieacs_cve_trafienia');
        $urzadzenia  = $this->db->prefixTable('mcs_genieacs_cve_urzadzenia');
        $this->db->query("DROP TABLE IF EXISTS {$trafienia}");
        $this->db->query("DROP TABLE IF EXISTS {$urzadzenia}");

        $this->db->query(
            "CREATE TABLE {$urzadzenia} (
                device_id VARCHAR(255) PRIMARY KEY,
                oui VARCHAR(16) NOT NULL DEFAULT '',
                producent VARCHAR(128) NOT NULL DEFAULT '',
                model VARCHAR(128) NOT NULL DEFAULT '',
                firmware VARCHAR(128) NOT NULL DEFAULT '',
                external_ip VARCHAR(45) NULL,
                wan_mac VARCHAR(17) NULL,
                resolved_ip VARCHAR(45) NULL,
                serial VARCHAR(64) NOT NULL DEFAULT '',
                ostatni_seen_at TEXT NULL,
                trafienia_cve INTEGER NOT NULL DEFAULT 0
            )",
        );

        $this->db->query(
            "CREATE TABLE {$trafienia} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                device_id VARCHAR(255) NOT NULL,
                cve VARCHAR(32) NOT NULL,
                external_ip VARCHAR(45) NULL,
                model VARCHAR(128) NOT NULL DEFAULT '',
                firmware VARCHAR(128) NOT NULL DEFAULT '',
                kev BOOLEAN NOT NULL DEFAULT 0,
                epss_score NUMERIC(6,5) NULL,
                kategoria VARCHAR(32) NOT NULL DEFAULT 'cpe_cve',
                aktywne BOOLEAN NOT NULL DEFAULT 1,
                pierwsze_at TEXT NULL,
                ostatnie_at TEXT NULL,
                zdjete_at TEXT NULL,
                incydent_id INTEGER NULL,
                UNIQUE (device_id, cve)
            )",
        );

        $this->db->table('mcs_genieacs_cve_urzadzenia')->insertBatch([
            ['device_id' => 'DEV-1', 'producent' => 'MikroTik', 'model' => 'RB4011', 'firmware' => '7.12.1', 'external_ip' => '203.0.113.10'],
            ['device_id' => 'DEV-2', 'producent' => 'TP-Link', 'model' => 'Archer NX200', 'firmware' => '1.2.0', 'external_ip' => '203.0.113.10'],
        ]);

        $this->db->table('mcs_genieacs_cve_trafienia')->insertBatch([
            // aktywne, dla tego IP — ma wrócić (KEV wyżej niż samo EPSS)
            ['device_id' => 'DEV-1', 'cve' => 'CVE-2026-0001', 'external_ip' => '203.0.113.10', 'model' => 'RB4011', 'firmware' => '7.12.1', 'kev' => 0, 'epss_score' => 0.95, 'aktywne' => 1, 'pierwsze_at' => '2026-11-30 10:00:00+00:00', 'ostatnie_at' => '2026-11-30 10:00:00+00:00', 'zdjete_at' => null],
            ['device_id' => 'DEV-1', 'cve' => 'CVE-2026-0002', 'external_ip' => '203.0.113.10', 'model' => 'RB4011', 'firmware' => '7.12.1', 'kev' => 1, 'epss_score' => 0.50, 'aktywne' => 1, 'pierwsze_at' => '2026-11-30 10:00:00+00:00', 'ostatnie_at' => '2026-11-30 10:00:00+00:00', 'zdjete_at' => null],
            ['device_id' => 'DEV-2', 'cve' => 'CVE-2026-0003', 'external_ip' => '203.0.113.10', 'model' => 'Archer NX200', 'firmware' => '1.2.0', 'kev' => 0, 'epss_score' => 0.99, 'aktywne' => 1, 'pierwsze_at' => '2026-11-30 10:00:00+00:00', 'ostatnie_at' => '2026-11-30 10:00:00+00:00', 'zdjete_at' => null],
            // zdjęte (aktywne=0) — ma być pominięte
            ['device_id' => 'DEV-2', 'cve' => 'CVE-2026-0004', 'external_ip' => '203.0.113.10', 'model' => 'Archer NX200', 'firmware' => '1.2.0', 'kev' => 1, 'epss_score' => 0.99, 'aktywne' => 0, 'pierwsze_at' => '2026-11-29 10:00:00+00:00', 'ostatnie_at' => '2026-11-29 10:00:00+00:00', 'zdjete_at' => '2026-11-30 10:00:00+00:00'],
            // inne IP — ma być pominięte
            ['device_id' => 'DEV-1', 'cve' => 'CVE-2026-0005', 'external_ip' => '198.51.100.7', 'model' => 'RB4011', 'firmware' => '7.12.1', 'kev' => 1, 'epss_score' => 0.99, 'aktywne' => 1, 'pierwsze_at' => '2026-11-30 10:00:00+00:00', 'ostatnie_at' => '2026-11-30 10:00:00+00:00', 'zdjete_at' => null],
            // trafienie bez wiersza w inwentarzu — LEFT JOIN daje producent NULL
            ['device_id' => 'DEV-X', 'cve' => 'CVE-2026-0006', 'external_ip' => '203.0.113.10', 'model' => 'Nieznany', 'firmware' => '', 'kev' => 0, 'epss_score' => 0.10, 'aktywne' => 1, 'pierwsze_at' => '2026-11-30 10:00:00+00:00', 'ostatnie_at' => '2026-11-30 10:00:00+00:00', 'zdjete_at' => null],
        ]);
    }

    protected function tearDown(): void
    {
        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('mcs_genieacs_cve_trafienia'));
        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('mcs_genieacs_cve_urzadzenia'));
        parent::tearDown();
    }

    public function testDlaIpZwracaProducentaZInwentarzaIFiltruje(): void
    {
        $wynik = (new CpeTrafienia($this->db))->dlaIp('203.0.113.10');

        $this->assertCount(4, $wynik);

        // Sortowanie: najpierw KEV, potem EPSS malejąco.
        $this->assertSame(
            ['CVE-2026-0002', 'CVE-2026-0003', 'CVE-2026-0001', 'CVE-2026-0006'],
            array_column($wynik, 'cve'),
        );

        $poCve = array_column($wynik, null, 'cve');
        $this->assertSame('MikroTik', $poCve['CVE-2026-0001']['producent']);
        $this->assertSame('TP-Link', $poCve['CVE-2026-0003']['producent']);
        $this->assertSame('DEV-1', $poCve['CVE-2026-0001']['device_id']);
        $this->assertSame('RB4011', $poCve['CVE-2026-0001']['model']);
        $this->assertSame('7.12.1', $poCve['CVE-2026-0001']['firmware']);
        $this->assertEquals(0.95, (float) $poCve['CVE-2026-0001']['epss_score']);

        // Brak wiersza w inwentarzu — LEFT JOIN, producent NULL (nie błąd zapytania).
        $this->assertNull($poCve['CVE-2026-0006']['producent']);
    }

    public function testDlaIpPusteDlaNieznanegoIp(): void
    {
        $this->assertSame([], (new CpeTrafienia($this->db))->dlaIp('192.0.2.1'));
    }

    public function testBrakTabeliRzucaWyjatek(): void
    {
        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('mcs_genieacs_cve_trafienia'));

        $this->expectException(\Throwable::class);
        (new CpeTrafienia($this->db))->dlaIp('203.0.113.10');
    }
}
