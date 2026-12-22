<?php

use App\Libraries\Enrichment\IsmaliciousClient;
use App\Libraries\Enrichment\IsmaliciousSerwis;
use App\Libraries\Enrichment\LmsMapowanieSerwis;
use App\Libraries\Enrichment\SpamratsClient;
use App\Libraries\Enrichment\SpamratsSerwis;
use App\Libraries\Enrichment\SprawdzPomiarySerwis;
use App\Libraries\Enrichment\SpeedtestSerwis;
use App\Libraries\ImportKoperta;
use App\Libraries\SourcePluginInterface;
use App\Models\ImportModel;
use App\Models\PluginModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Błąd bazy w trakcie pobierz() (DatabaseException dziedziczy po RuntimeException)
 * nie może omijać zapisu porażki: import ma mieć status 'blad', health_ok=false,
 * a health_msg bez surowej treści błędu bazy (komunikat przez BladUi).
 * Na zewnątrz zawsze wychodzi pierwotny wyjątek.
 *
 * @internal
 */
final class PluginBladBazyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    public const BLAD_BAZY   = 'SQLSTATE[HY000]: General error: 1 no such table: mcs_sekret_test';
    public const BLAD_ZRODLA = 'komunikat źródła test';

    private const ZRODLA = ['sprawdz_pomiary', 'speedtest', 'lms_mapowanie', 'spamrats', 'ismalicious'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['mcs_pluginy', 'mcs_importy', 'mcs_ustawienia'] as $nazwa) {
            $tabela = $this->db->prefixTable($nazwa);
            $this->db->query("DROP TABLE IF EXISTS {$tabela}");
        }

        $pluginy = $this->db->prefixTable('mcs_pluginy');
        $this->db->query(
            "CREATE TABLE {$pluginy} (
                zrodlo VARCHAR(50) PRIMARY KEY,
                nazwa VARCHAR(100) NULL,
                opis TEXT NULL,
                import_wstrzymany BOOLEAN NOT NULL DEFAULT 0,
                ukryty_w_ui BOOLEAN NOT NULL DEFAULT 0,
                health_at TEXT NULL,
                health_ok BOOLEAN NULL,
                health_msg TEXT NULL
            )",
        );

        $importy = $this->db->prefixTable('mcs_importy');
        $this->db->query(
            "CREATE TABLE {$importy} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                zrodlo VARCHAR(50) NOT NULL,
                id_wiadomosci TEXT NULL,
                rozpoczeto_at TEXT NOT NULL,
                zakonczono_at TEXT NULL,
                status VARCHAR(20) NOT NULL,
                checksum VARCHAR(255) NULL,
                meta_json TEXT NULL,
                blad_text TEXT NULL
            )",
        );

        $ustawienia = $this->db->prefixTable('mcs_ustawienia');
        $this->db->query(
            "CREATE TABLE {$ustawienia} (
                klucz VARCHAR(100) PRIMARY KEY,
                wartosc TEXT NULL,
                updated_at TEXT NULL
            )",
        );

        foreach (self::ZRODLA as $zrodlo) {
            $this->db->table('mcs_pluginy')->insert(['zrodlo' => $zrodlo, 'nazwa' => $zrodlo]);
        }
    }

    protected function tearDown(): void
    {
        foreach (['mcs_pluginy', 'mcs_importy', 'mcs_ustawienia'] as $nazwa) {
            $tabela = $this->db->prefixTable($nazwa);
            $this->db->query("DROP TABLE IF EXISTS {$tabela}");
        }
        parent::tearDown();
    }

    public static function zrodlaPluginow(): iterable
    {
        foreach (self::ZRODLA as $zrodlo) {
            yield $zrodlo => [$zrodlo];
        }
    }

    /**
     * @dataProvider zrodlaPluginow
     */
    public function testBladBazyZapisujePorezkeImportuIHealth(string $zrodlo): void
    {
        [$plugin, $koperta] = $this->pluginDla($zrodlo, 'blad_bazy');

        try {
            $plugin->pobierz();
            $this->fail('Oczekiwano DatabaseException z serwisu.');
        } catch (DatabaseException $e) {
            // Na zewnątrz wychodzi pierwotny wyjątek, bez opakowania.
            $this->assertSame(self::BLAD_BAZY, $e->getMessage());
        }

        $this->assertSame(1, $koperta->ileZakonczBlad, 'Porażka ma być zapisana dokładnie raz.');

        $import = $this->ostatniImport($zrodlo);
        $this->assertNotNull($import);
        $this->assertSame('blad', $import['status']);

        $health = model(PluginModel::class)->find($zrodlo);
        $this->assertFalse(PluginModel::jakoBool($health['health_ok'] ?? null));
        $msg = (string) ($health['health_msg'] ?? '');
        $this->assertNotSame('', $msg);
        $this->assertStringNotContainsString('SQLSTATE', $msg);
        $this->assertStringNotContainsString('mcs_sekret_test', $msg);
    }

    /**
     * @dataProvider zrodlaPluginow
     */
    public function testBladZrodlaZapisujePorezkeDokladnieRaz(string $zrodlo): void
    {
        [$plugin, $koperta] = $this->pluginDla($zrodlo, 'blad_zrodla');

        try {
            $plugin->pobierz();
            $this->fail('Oczekiwano RuntimeException z komunikatem źródła.');
        } catch (\RuntimeException $e) {
            $this->assertSame(self::BLAD_ZRODLA, $e->getMessage());
        }

        $this->assertSame(1, $koperta->ileZakonczBlad, 'Porażka ma być zapisana dokładnie raz.');

        $import = $this->ostatniImport($zrodlo);
        $this->assertNotNull($import);
        $this->assertSame('blad', $import['status']);
        $this->assertSame(self::BLAD_ZRODLA, $import['blad_text']);

        $health = model(PluginModel::class)->find($zrodlo);
        $this->assertFalse(PluginModel::jakoBool($health['health_ok'] ?? null));
        $this->assertStringContainsString(self::BLAD_ZRODLA, (string) ($health['health_msg'] ?? ''));
    }

    /**
     * @return array{0: SourcePluginInterface, 1: LiczacyImportKoperta}
     */
    private function pluginDla(string $zrodlo, string $scenariusz): array
    {
        $koperta = new LiczacyImportKoperta(model(ImportModel::class), $this->db);

        $plugin = match ($zrodlo) {
            'sprawdz_pomiary' => new \McsPluginy\sprawdz_pomiary\Plugin($koperta, new StubSprawdzPomiarySerwis($scenariusz)),
            'speedtest'       => new \McsPluginy\speedtest\Plugin($koperta, new StubSpeedtestSerwis($scenariusz)),
            'lms_mapowanie'   => new \McsPluginy\lms_mapowanie\Plugin($koperta, new StubLmsMapowanieSerwis($scenariusz)),
            'spamrats'        => new \McsPluginy\spamrats\Plugin($koperta, new StubSpamratsSerwis($scenariusz), new SpamratsClient()),
            'ismalicious'     => new \McsPluginy\ismalicious\Plugin($koperta, new StubIsmaliciousSerwis($scenariusz), new IsmaliciousClient()),
        };

        return [$plugin, $koperta];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function ostatniImport(string $zrodlo): ?array
    {
        return model(ImportModel::class)->where('zrodlo', $zrodlo)->orderBy('id', 'DESC')->first();
    }
}

/**
 * ImportKoperta licząca wywołania zakonczBlad — test sprawdza, że porażka
 * zapisuje się dokładnie raz (bez podwójnego zapisu w catch).
 */
final class LiczacyImportKoperta extends ImportKoperta
{
    public int $ileZakonczBlad = 0;

    public function zakonczBlad(int $importId, string $blad, array $metaDodatek = []): void
    {
        $this->ileZakonczBlad++;
        parent::zakonczBlad($importId, $blad, $metaDodatek);
    }
}

final class StubSprawdzPomiarySerwis extends SprawdzPomiarySerwis
{
    public function __construct(private string $scenariusz) {}

    public function checksumZrodel(): ?string
    {
        return null;
    }

    public function sync(): array
    {
        if ($this->scenariusz === 'blad_bazy') {
            throw new DatabaseException(PluginBladBazyTest::BLAD_BAZY);
        }

        return ['ok' => false, 'blad' => PluginBladBazyTest::BLAD_ZRODLA, 'tryb' => 'fixture'];
    }
}

final class StubSpeedtestSerwis extends SpeedtestSerwis
{
    public function __construct(private string $scenariusz) {}

    public function checksumZrodel(): ?string
    {
        return null;
    }

    public function sync(): array
    {
        if ($this->scenariusz === 'blad_bazy') {
            throw new DatabaseException(PluginBladBazyTest::BLAD_BAZY);
        }

        return ['ok' => false, 'blad' => PluginBladBazyTest::BLAD_ZRODLA, 'tryb' => 'fixture'];
    }
}

final class StubLmsMapowanieSerwis extends LmsMapowanieSerwis
{
    public function __construct(private string $scenariusz) {}

    public function sync(bool $force = true): array
    {
        if ($this->scenariusz === 'blad_bazy') {
            throw new DatabaseException(PluginBladBazyTest::BLAD_BAZY);
        }

        return ['ok' => false, 'blad' => PluginBladBazyTest::BLAD_ZRODLA, 'tryb' => 'fixture'];
    }
}

final class StubSpamratsSerwis extends SpamratsSerwis
{
    public function __construct(private string $scenariusz) {}

    public function hasFixture(): bool
    {
        return true;
    }

    public function sprawdz(string $ip, bool $force = false): array
    {
        if ($this->scenariusz === 'blad_bazy') {
            throw new DatabaseException(PluginBladBazyTest::BLAD_BAZY);
        }

        return ['ok' => false, 'blad' => PluginBladBazyTest::BLAD_ZRODLA, 'tryb' => 'fixture', 'ip' => $ip, 'wynik' => null];
    }
}

final class StubIsmaliciousSerwis extends IsmaliciousSerwis
{
    public function __construct(private string $scenariusz) {}

    public function hasFixture(): bool
    {
        return true;
    }

    public function sprawdz(string $ip, bool $force = false): array
    {
        if ($this->scenariusz === 'blad_bazy') {
            throw new DatabaseException(PluginBladBazyTest::BLAD_BAZY);
        }

        return ['ok' => false, 'blad' => PluginBladBazyTest::BLAD_ZRODLA, 'tryb' => 'fixture', 'ip' => $ip, 'wynik' => null];
    }
}
