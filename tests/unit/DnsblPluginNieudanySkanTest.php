<?php

use App\Libraries\Enrichment\DnsblClient;
use App\Libraries\Enrichment\DnsblSerwis;
use App\Libraries\ImportKoperta;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\Siec\CidrMatcher;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use McsPluginy\dnsbl\Plugin;

/**
 * Nieudany stary skan DNSBL: import `blad` i brak ponowienia przy następnym cronie.
 *
 * @internal
 */
final class DnsblPluginNieudanySkanTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    private const TABELE = ['mcs_importy', 'mcs_enrichment_dnsbl', 'mcs_pluginy'];

    protected function setUp(): void
    {
        parent::setUp();
        (new \App\Libraries\PluginRegistry())->zaladuj();
        $this->usunTabele();
        $p = fn (string $t): string => $this->db->prefixTable($t);
        $this->db->query("CREATE TABLE {$p('mcs_importy')} (id INTEGER PRIMARY KEY AUTOINCREMENT, zrodlo VARCHAR(50) NOT NULL,
            id_wiadomosci TEXT NULL, rozpoczeto_at TEXT NOT NULL, zakonczono_at TEXT NULL, status VARCHAR(20) NOT NULL,
            checksum VARCHAR(255) NULL, meta_json TEXT NULL, blad_text TEXT NULL)");
        $this->db->query("CREATE TABLE {$p('mcs_enrichment_dnsbl')} (ip VARCHAR(45) PRIMARY KEY, listy_json TEXT NULL,
            checked_at TEXT NULL)");
        $this->db->query("CREATE TABLE {$p('mcs_pluginy')} (zrodlo VARCHAR(50) PRIMARY KEY, health_ok INTEGER NULL,
            health_msg TEXT NULL, health_at TEXT NULL, updated_at TEXT NULL)");
        $this->db->table('mcs_pluginy')->insert(['zrodlo' => 'dnsbl']);
        putenv('mcs.as.cidry=91.231.70.0/28');
        $_ENV['mcs.as.cidry']         = '91.231.70.0/28';
        $_ENV['mcs.dnsbl.forceZakres'] = 'as';
    }

    protected function tearDown(): void
    {
        putenv('mcs.as.cidry');
        unset($_ENV['mcs.as.cidry'], $_ENV['mcs.dnsbl.forceZakres']);
        $this->usunTabele();
        parent::tearDown();
    }

    public function testNieudanySkanNieRuszaPonownieZaraz(): void
    {
        $zapytania = 0;
        $client    = new DnsblClient(['spamcop' => 'bl.spamcop.net'], static function () use (&$zapytania): bool {
            $zapytania++;

            return false;
        });
        $serwis = new DnsblSerwis(
            $client,
            asMatcher: new AsMatcher(new CidrMatcher()),
            cidr: new CidrMatcher(),
            db: $this->db,
            fixturePath: '',
        );
        $plugin = new Plugin(new ImportKoperta(), $serwis, $client);

        try {
            $plugin->pobierz();
            $this->fail('oczekiwany wyjątek');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('przerwany', $e->getMessage());
        }
        $this->assertSame(5, $zapytania);

        $plugin->pobierz();

        $this->assertSame(5, $zapytania, 'drugi przebieg w ciągu godziny nie pyta DNS');
        $this->assertSame(['blad'], array_column($this->db->table('mcs_importy')->get()->getResultArray(), 'status'));
        $zdrowie = $this->db->table('mcs_pluginy')->get()->getRowArray();
        $this->assertSame(0, (int) $zdrowie['health_ok']);
        $this->assertStringContainsString('nieudana', (string) $zdrowie['health_msg']);
    }

    private function usunTabele(): void
    {
        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
    }
}
