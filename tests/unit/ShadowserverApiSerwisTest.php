<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use McsPluginy\shadowserver_api\Klient;
use McsPluginy\shadowserver_api\Serwis;

/**
 * @internal
 */
final class ShadowserverApiSerwisTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    protected $refresh = false;

    protected $namespace = '';

    private const TABELE = [
        'mcs_incydenty', 'mcs_obserwacje',
        'mcs_shadowserver_api_stan', 'mcs_shadowserver_api_wiersze', 'mcs_shadowserver_api_historia',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->utworzTabele();
    }

    protected function tearDown(): void
    {
        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        parent::tearDown();
    }

    public function testDuplikatWOdpowiedziNieWywracaPrzebiegu(): void
    {
        $w = ['ip' => '91.231.80.10', 'port' => 25, 'tag' => ['smtp'], 'type' => 'scan', 'timestamp' => '2026-11-30 10:00:00'];
        $wynik = $this->serwis([$w, $w], 1_800_000_000)->uruchom();

        $this->assertSame('ok', $wynik['status'], $wynik['msg']);
        $this->assertSame(1, $wynik['incydenty']);
        $this->assertSame(1, $this->db->table('mcs_shadowserver_api_wiersze')->countAllResults());
        $this->assertSame(1, $this->db->table('mcs_incydenty')->countAllResults());
    }

    public function testDrugiPrzebiegPrzypinaIncydentDoWlasciwegoWiersza(): void
    {
        $stary = ['ip' => '91.231.80.10', 'port' => 25, 'tag' => 'smtp', 'type' => 'scan', 'timestamp' => '2026-11-29'];
        $this->serwis([$stary], 1_800_000_000)->uruchom();

        $nowy1 = ['ip' => '91.231.80.11', 'port' => 53, 'tag' => 'dns', 'type' => 'scan', 'timestamp' => '2026-11-30'];
        $nowy2 = ['ip' => '91.231.80.12', 'port' => 161, 'tag' => 'snmp', 'type' => 'scan', 'timestamp' => '2026-11-30'];
        // stary wiersz na początku listy: przed poprawką przesuwał indeks i mieszał incydenty
        $wynik = $this->serwis([$stary, $nowy1, $nowy2], 1_800_000_000 + 13 * 3600)->uruchom();

        $this->assertSame('ok', $wynik['status'], $wynik['msg']);
        $this->assertSame(2, $wynik['incydenty']);
        $this->assertSame(3, $this->db->table('mcs_shadowserver_api_wiersze')->countAllResults());

        $wiersze = $this->db->table('mcs_shadowserver_api_wiersze w')
            ->select('w.ip, i.podmiot')
            ->join('mcs_incydenty i', 'i.id = w.incydent_id', 'left')
            ->get()->getResultArray();
        foreach ($wiersze as $r) {
            $this->assertSame($r['ip'], $r['podmiot'], 'wiersz ' . $r['ip'] . ' wskazuje na incydent innego IP');
        }
    }

    /**
     * @param list<array<string, mixed>> $dane
     */
    private function serwis(array $dane, int $teraz): Serwis
    {
        $http = static function (string $url) use ($dane): array {
            $body = str_ends_with($url, 'test/ping') ? '{"pong":"ok"}' : (string) json_encode($dane);

            return ['ok' => true, 'http_code' => 200, 'body' => $body, 'blad' => ''];
        };

        return new Serwis(
            $this->db,
            new Klient('klucz-testowy', 'sekret-testowy', 10, $http),
            null,
            static fn (): int => $teraz,
            static fn (): int => 198050,
        );
    }

    private function utworzTabele(): void
    {
        $p = fn (string $t): string => $this->db->prefixTable($t);
        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $p($t));
        }
        $this->db->query("CREATE TABLE {$p('mcs_incydenty')} (id INTEGER PRIMARY KEY AUTOINCREMENT, zrodlo VARCHAR(50) NOT NULL,
            klucz_dedupu VARCHAR(255) NOT NULL, podmiot_typ VARCHAR(20) NOT NULL DEFAULT 'ip', podmiot VARCHAR(255) NOT NULL,
            pierwsze_widziane TEXT NOT NULL, ostatnio_widziane TEXT NOT NULL, waga VARCHAR(20) NOT NULL, wersja_wagi VARCHAR(20) NULL,
            kategoria VARCHAR(100) NOT NULL, tytul VARCHAR(255) NOT NULL, port INTEGER NULL, protokol VARCHAR(20) NULL,
            ukryty_w_ui BOOLEAN NOT NULL DEFAULT 0, UNIQUE (zrodlo, klucz_dedupu))");
        $this->db->query("CREATE TABLE {$p('mcs_obserwacje')} (id INTEGER PRIMARY KEY AUTOINCREMENT, incydent_id INTEGER NOT NULL,
            import_id INTEGER NULL, zaobserwowano_at TEXT NOT NULL, payload_json TEXT NULL, id_w_zrodle TEXT NULL)");
        $this->db->query("CREATE TABLE {$p('mcs_shadowserver_api_stan')} (id INTEGER PRIMARY KEY, ostatnia_proba_at TEXT NULL,
            ostatnie_ok_at TEXT NULL, nastepne_po TEXT NULL, bledy_z_rzedu INTEGER DEFAULT 0, ostatni_blad TEXT NULL,
            ostatni_blad_at TEXT NULL, wynik VARCHAR(16) DEFAULT 'brak', wynik_at TEXT NULL, wiersze INTEGER DEFAULT 0, incydenty INTEGER DEFAULT 0)");
        $this->db->query("INSERT INTO {$p('mcs_shadowserver_api_stan')} (id) VALUES (1)");
        $this->db->query("CREATE TABLE {$p('mcs_shadowserver_api_wiersze')} (id INTEGER PRIMARY KEY AUTOINCREMENT, ip VARCHAR(45) NOT NULL,
            port INTEGER NULL, protocol VARCHAR(8) NULL, tag VARCHAR(64) DEFAULT '', timestamp VARCHAR(32) DEFAULT '',
            incydent_id INTEGER NULL, pierwszy_raz TEXT NOT NULL, payload_json TEXT NULL, UNIQUE (ip, port, tag, timestamp))");
        $this->db->query("CREATE TABLE {$p('mcs_shadowserver_api_historia')} (id INTEGER PRIMARY KEY AUTOINCREMENT, started_at TEXT NOT NULL,
            zakonczono TEXT NULL, status VARCHAR(16) NOT NULL, wiersze INTEGER DEFAULT 0, incydenty INTEGER DEFAULT 0, blad TEXT NULL)");
    }
}
