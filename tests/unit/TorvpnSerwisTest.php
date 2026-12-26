<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use McsPluginy\torvpn\Klient;
use McsPluginy\torvpn\Serwis;

/**
 * Przebieg pluginu torvpn na SQLite :memory: — zapis paczkami i wycofanie po błędzie.
 *
 * @internal
 */
final class TorvpnSerwisTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    private const TABELE = ['mcs_torvpn_stan', 'mcs_torvpn_wpisy', 'mcs_torvpn_historia'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->usunTabele();
        $p = fn (string $t): string => $this->db->prefixTable($t);
        $this->db->query("CREATE TABLE {$p('mcs_torvpn_stan')} (
            id INTEGER PRIMARY KEY, ostatnia_proba_at TEXT NULL, ostatnie_ok_at TEXT NULL,
            nastepne_po TEXT NULL, bledy_z_rzedu INTEGER NOT NULL DEFAULT 0,
            ostatni_blad TEXT NULL, ostatni_blad_at TEXT NULL,
            wynik VARCHAR(16) NOT NULL DEFAULT 'brak', wynik_at TEXT NULL, wpisy INTEGER NOT NULL DEFAULT 0
        )");
        $this->db->table('mcs_torvpn_stan')->insert(['id' => 1]);
        $this->db->query("CREATE TABLE {$p('mcs_torvpn_wpisy')} (
            id INTEGER PRIMARY KEY AUTOINCREMENT, zrodlo TEXT NOT NULL, kategoria TEXT NOT NULL,
            ip TEXT NULL, cidr TEXT NULL, nazwa TEXT NULL, import_at TEXT NOT NULL,
            UNIQUE (zrodlo, cidr, ip)
        )");
        $this->db->query("CREATE TABLE {$p('mcs_torvpn_historia')} (
            id INTEGER PRIMARY KEY AUTOINCREMENT, started_at TEXT NOT NULL, zakonczono TEXT NULL,
            status TEXT NOT NULL, zrodla INTEGER NOT NULL DEFAULT 0,
            wpisy INTEGER NOT NULL DEFAULT 0, blad TEXT NULL
        )");
        $this->db->table('mcs_torvpn_wpisy')->insert([
            'zrodlo' => 'tor_exit', 'kategoria' => 'tor', 'ip' => '192.0.2.1', 'import_at' => '2000-01-01 00:00:00+00:00',
        ]);
    }

    protected function tearDown(): void
    {
        $this->usunTabele();
        parent::tearDown();
    }

    public function testWiecejNizPaczkaZapisujeWszystkoIUsuwaStare(): void
    {
        $wynik = $this->serwis()->uruchom();

        $this->assertSame('ok', $wynik['status'], $wynik['msg']);
        $this->assertSame(1201, $this->db->table('mcs_torvpn_wpisy')->where('zrodlo', 'tor_exit')->countAllResults());
        $this->assertSame(0, $this->db->table('mcs_torvpn_wpisy')->where('ip', '192.0.2.1')->countAllResults());
    }

    public function testBladWDrugiejPaczceNieZmieniaDanych(): void
    {
        // 10.0.2.200 to 712. adres listy — druga paczka
        $this->db->query('CREATE TRIGGER torvpn_blad BEFORE INSERT ON ' . $this->db->prefixTable('mcs_torvpn_wpisy')
            . " WHEN NEW.ip = '10.0.2.200' BEGIN SELECT RAISE(ABORT, 'blad testowy'); END");

        $wynik = $this->serwis()->uruchom();

        $this->assertSame('blad', $wynik['status']);
        $wiersze = $this->db->table('mcs_torvpn_wpisy')->get()->getResultArray();
        $this->assertSame(['192.0.2.1'], array_column($wiersze, 'ip'));
        $this->assertSame(0, $this->db->transDepth);
        $this->assertTrue($this->db->transStatus(), 'kolejne transakcje w procesie muszą działać');
        $this->assertSame(1, (int) $this->db->table('mcs_torvpn_stan')->get()->getRowArray()['bledy_z_rzedu']);
    }

    private function serwis(): Serwis
    {
        $lista = implode("\n", array_map(
            static fn (int $i): string => '10.0.' . intdiv($i, 256) . '.' . ($i % 256),
            range(1, 1201),
        ));
        $klient = new Klient(5, static fn (string $url): array => [
            'ok' => true, 'http_code' => 200, 'blad' => '',
            'body' => str_contains($url, 'torproject') ? $lista : '',
        ]);

        return new Serwis($this->db, $klient, static fn (): int => 1_800_000_000);
    }

    private function usunTabele(): void
    {
        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
    }
}
