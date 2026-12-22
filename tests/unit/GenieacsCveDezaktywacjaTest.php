<?php

use App\Libraries\IncydentZapis;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\StanGodzinny;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use McsPluginy\genieacs_cve\Klient;
use McsPluginy\genieacs_cve\Parser;
use McsPluginy\genieacs_cve\Serwis;

/**
 * genieacs_cve: trafienia, które nie wróciły w przebiegu, dostają aktywne=false
 * i zdjete_at; powrót podatności czyści zdjete_at; pusta lista urządzeń nic nie zdejmuje.
 *
 * @internal
 */
final class GenieacsCveDezaktywacjaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    /** Ustany znacznik czasu pierwszego przebiegu; kolejne +30000 s (ponad MIN_ODSTEP_S = 6 h). */
    private const T0 = 1764547200;

    private const CVE = 'CVE-2026-0001';

    protected function setUp(): void
    {
        parent::setUp();

        $tabele = [
            'mcs_ustawienia',
            'mcs_kev_epss',
            'mcs_genieacs_cve_stan',
            'mcs_genieacs_cve_urzadzenia',
            'mcs_genieacs_cve_trafienia',
            'mcs_genieacs_cve_historia',
        ];
        foreach ($tabele as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }

        $this->db->query(
            'CREATE TABLE ' . $this->db->prefixTable('mcs_ustawienia') . ' (
                klucz VARCHAR(255) PRIMARY KEY,
                wartosc TEXT NULL,
                updated_at TEXT NULL
            )',
        );
        $this->db->query(
            'CREATE TABLE ' . $this->db->prefixTable('mcs_kev_epss') . ' (
                cve VARCHAR(32) PRIMARY KEY,
                kev BOOLEAN NOT NULL DEFAULT 0,
                kev_date_released TEXT NULL,
                kev_due_date TEXT NULL,
                kev_vulnerability TEXT NULL,
                kev_action TEXT NULL,
                kev_ransomware VARCHAR(16) NOT NULL DEFAULT \'Unknown\',
                epss_score NUMERIC(6,5) NULL,
                epss_percentile NUMERIC(6,5) NULL,
                cwes VARCHAR(255) NULL,
                ostatni_import_at TEXT NULL
            )',
        );
        $this->db->query(
            'CREATE TABLE ' . $this->db->prefixTable('mcs_genieacs_cve_stan') . ' (
                id INTEGER PRIMARY KEY,
                ostatnia_proba_at TEXT NULL,
                ostatnie_ok_at TEXT NULL,
                nastepne_po TEXT NULL,
                bledy_z_rzedu INTEGER NOT NULL DEFAULT 0,
                wynik VARCHAR(16) NOT NULL DEFAULT \'brak\',
                wynik_at TEXT NULL,
                urzadzenia INTEGER NOT NULL DEFAULT 0,
                trafienia INTEGER NOT NULL DEFAULT 0
            )',
        );
        $this->db->query(
            'CREATE TABLE ' . $this->db->prefixTable('mcs_genieacs_cve_urzadzenia') . ' (
                device_id VARCHAR(255) PRIMARY KEY,
                oui VARCHAR(16) NOT NULL DEFAULT \'\',
                producent VARCHAR(128) NOT NULL DEFAULT \'\',
                model VARCHAR(128) NOT NULL DEFAULT \'\',
                firmware VARCHAR(128) NOT NULL DEFAULT \'\',
                external_ip VARCHAR(45) NULL,
                wan_mac VARCHAR(17) NULL,
                resolved_ip VARCHAR(45) NULL,
                serial VARCHAR(64) NOT NULL DEFAULT \'\',
                ostatni_seen_at TEXT NULL,
                trafienia_cve INTEGER NOT NULL DEFAULT 0
            )',
        );
        $this->db->query(
            'CREATE TABLE ' . $this->db->prefixTable('mcs_genieacs_cve_trafienia') . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                device_id VARCHAR(255) NOT NULL,
                cve VARCHAR(32) NOT NULL,
                external_ip VARCHAR(45) NULL,
                model VARCHAR(128) NOT NULL DEFAULT \'\',
                firmware VARCHAR(128) NOT NULL DEFAULT \'\',
                kev BOOLEAN NOT NULL DEFAULT 0,
                epss_score NUMERIC(6,5) NULL,
                kategoria VARCHAR(32) NOT NULL DEFAULT \'cpe_cve\',
                aktywne BOOLEAN NOT NULL DEFAULT 1,
                pierwsze_at TEXT NULL,
                ostatnie_at TEXT NULL,
                zdjete_at TEXT NULL,
                incydent_id INTEGER NULL,
                UNIQUE (device_id, cve)
            )',
        );
        $this->db->query(
            'CREATE TABLE ' . $this->db->prefixTable('mcs_genieacs_cve_historia') . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                at TEXT NOT NULL,
                zdarzenie VARCHAR(24) NOT NULL,
                opis TEXT NULL
            )',
        );

        $this->db->table('mcs_genieacs_cve_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'urzadzenia' => 0, 'trafienia' => 0]);
        // Matchowanie AS wyłączone — test nie zależy od konfiguracji „naszych IP”.
        $this->db->table('mcs_ustawienia')->insert(['klucz' => 'as_wlaczone', 'wartosc' => 'nie', 'updated_at' => '']);
        $this->db->table('mcs_kev_epss')->insert([
            'cve'                => self::CVE,
            'kev'                => 1,
            'kev_vulnerability'  => 'MikroTik RB4011 RouterOS privilege escalation',
            'epss_score'         => 0.95,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['mcs_ustawienia', 'mcs_kev_epss', 'mcs_genieacs_cve_stan', 'mcs_genieacs_cve_urzadzenia', 'mcs_genieacs_cve_trafienia', 'mcs_genieacs_cve_historia'] as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        parent::tearDown();
    }

    public function testDezaktywacjaGdyModelStajeSieNiepodatny(): void
    {
        $w1 = $this->serwis([$this->urzadzenie('RB4011')], self::T0)->uruchom();
        $this->assertSame('ok', $w1['status']);
        $this->assertStringContainsString('zdjęte=0', $w1['msg']);

        $t = $this->trafienie();
        $this->assertNotNull($t);
        $this->assertSame(1, (int) $t['aktywne']);
        $this->assertNull($t['zdjete_at']);

        // Drugi przebieg: to samo urządzenie, ale model bez dopasowania CVE.
        $w2 = $this->serwis([$this->urzadzenie('RB750Gr3')], self::T0 + 30000)->uruchom();
        $this->assertSame('ok', $w2['status']);
        $this->assertStringContainsString('zdjęte=1', $w2['msg']);

        $t = $this->trafienie();
        $this->assertSame(0, (int) $t['aktywne']);
        $this->assertSame(gmdate('Y-m-d H:i:sP', self::T0 + 30000), $t['zdjete_at']);

        $historia = $this->db->table('mcs_genieacs_cve_historia')->orderBy('id', 'DESC')->limit(1)->get()->getRowArray();
        $this->assertStringContainsString('zdjęte: 1', (string) $historia['opis']);
    }

    public function testPustaListaUrzadzenNicNieDezaktywuje(): void
    {
        $w1 = $this->serwis([$this->urzadzenie('RB4011')], self::T0)->uruchom();
        $this->assertSame('ok', $w1['status']);

        // Pusta odpowiedź GenieACS to nie dowód naprawy.
        $w2 = $this->serwis([], self::T0 + 30000)->uruchom();
        $this->assertSame('ok', $w2['status']);
        $this->assertStringContainsString('zdjęte=0', $w2['msg']);

        $t = $this->trafienie();
        $this->assertSame(1, (int) $t['aktywne']);
        $this->assertNull($t['zdjete_at']);
    }

    public function testPowrotPodatnosciCzesciZdjeteAt(): void
    {
        $this->serwis([$this->urzadzenie('RB4011')], self::T0)->uruchom();
        $w2 = $this->serwis([$this->urzadzenie('RB750Gr3')], self::T0 + 30000)->uruchom();
        $this->assertStringContainsString('zdjęte=1', $w2['msg']);
        $this->assertSame(0, (int) $this->trafienie()['aktywne']);

        // Podatność wróciła — upsert ma wyczyścić zdjete_at i ustawić aktywne=true.
        $w3 = $this->serwis([$this->urzadzenie('RB4011')], self::T0 + 60000)->uruchom();
        $this->assertSame('ok', $w3['status']);
        $this->assertStringContainsString('zdjęte=0', $w3['msg']);

        $t = $this->trafienie();
        $this->assertSame(1, (int) $t['aktywne']);
        $this->assertNull($t['zdjete_at']);
        $this->assertSame(gmdate('Y-m-d H:i:sP', self::T0 + 60000), $t['ostatnie_at']);
    }

    /**
     * @param list<array<string, mixed>> $urzadzenia surowe urządzenia z NBI
     */
    private function serwis(array $urzadzenia, int $teraz): Serwis
    {
        $http = static fn (string $url, array $headers, int $timeout): array => [
            'ok'        => true,
            'http_code' => 200,
            'body'      => json_encode($urzadzenia),
            'error'     => '',
        ];

        return new Serwis(
            new Klient('https://genieacs.example.net:7557', 'user', 'pass', $http),
            new Parser(),
            new StanGodzinny(),
            new AsMatcher(),
            new IncydentZapis($this->db),
            $this->db,
            $teraz,
        );
    }

    /**
     * @return array<string, mixed> surowe urządzenie GenieACS (TR-069)
     */
    private function urzadzenie(string $model): array
    {
        return [
            '_deviceId' => ['_id' => 'DEV-1', '_OUI' => '001122', '_SerialNumber' => 'SN1'],
            'InternetGatewayDevice' => [
                'DeviceInfo' => [
                    'Manufacturer' => 'MikroTik',
                    'ModelName'    => $model,
                ],
                'SoftwareVersion' => ['FirmwareVersion' => '7.12.1'],
                'WANDevice' => [
                    1 => ['WANConnectionDevice' => [
                        1 => ['WANIPConnection' => [
                            1 => ['ExternalIPAddress' => '203.0.113.10'],
                        ]],
                    ]],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function trafienie(): ?array
    {
        $w = $this->db->table('mcs_genieacs_cve_trafienia')
            ->where('device_id', 'DEV-1')
            ->where('cve', self::CVE)
            ->get()->getRowArray();

        return $w !== null ? $w : null;
    }
}
