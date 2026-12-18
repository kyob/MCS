<?php

use App\Libraries\Enrichment\SprawdzPomiarySerwis;
use App\Libraries\IncydentZapis;
use App\Libraries\OpcjeMcs;
use App\Models\SprawdzPomiaryModel;
use App\Models\UstawieniaModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class SprawdzPomiaryAlertyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    /** 2026-12-23 12:00 UTC = środa, w Warszawie 13:00, tydzień ISO 2026-W52. */
    private const TERAZ = 1798027200; // strtotime('2026-12-23 12:00:00 UTC')

    protected function setUp(): void
    {
        parent::setUp();
        OpcjeMcs::resetuj();

        $pomiary    = $this->db->prefixTable('mcs_sprawdz_pomiary');
        $lms        = $this->db->prefixTable('mcs_enrichment_lms');
        $incydenty  = $this->db->prefixTable('mcs_incydenty');
        $obserwacje = $this->db->prefixTable('mcs_obserwacje');
        foreach ([$obserwacje, $incydenty, $lms, $pomiary] as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
        $this->db->query(
            "CREATE TABLE {$pomiary} (
                zrodlo_id INTEGER PRIMARY KEY,
                zmierzono_at TEXT NOT NULL,
                ip VARCHAR(45) NOT NULL,
                down_mbps REAL NOT NULL,
                up_mbps REAL NOT NULL,
                plan VARCHAR(32) NULL,
                pct_down INTEGER NULL,
                pct_up INTEGER NULL,
                ok BOOLEAN NULL,
                env_conn VARCHAR(16) NULL,
                env_link VARCHAR(16) NULL,
                env_quiet VARCHAR(16) NULL,
                mobile BOOLEAN NULL,
                report_id VARCHAR(32) NULL,
                raw_json TEXT NULL,
                lat_idle_ms REAL NULL,
                lat_down_ms REAL NULL,
                lat_up_ms REAL NULL,
                jitter_ms REAL NULL,
                przerwy INTEGER NULL,
                proby INTEGER NULL,
                created_at TEXT NOT NULL
            )",
        );
        $this->db->query(
            "CREATE TABLE {$lms} (
                ip VARCHAR(45) PRIMARY KEY,
                node_id INTEGER NULL,
                komputer VARCHAR(255) NULL,
                node_login VARCHAR(64) NULL,
                customer_id INTEGER NULL,
                abonent VARCHAR(255) NULL,
                customer_lastname VARCHAR(255) NULL,
                customer_name VARCHAR(255) NULL,
                netid INTEGER NULL,
                access INTEGER NULL,
                trafiony INTEGER NULL,
                raw_json TEXT NULL,
                zrodlo_danych VARCHAR(32) NULL,
                checked_at TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )",
        );
        $this->db->query(
            "CREATE TABLE {$incydenty} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                zrodlo VARCHAR(50) NOT NULL,
                klucz_dedupu VARCHAR(255) NOT NULL,
                podmiot_typ VARCHAR(20) NOT NULL DEFAULT 'ip',
                podmiot VARCHAR(255) NOT NULL,
                pierwsze_widziane TEXT NOT NULL,
                ostatnio_widziane TEXT NOT NULL,
                waga VARCHAR(20) NOT NULL,
                wersja_wagi VARCHAR(20) NULL,
                kategoria VARCHAR(100) NOT NULL,
                tytul VARCHAR(255) NOT NULL,
                port INTEGER NULL,
                protokol VARCHAR(20) NULL,
                ukryty_w_ui BOOLEAN NOT NULL DEFAULT 0,
                UNIQUE (zrodlo, klucz_dedupu)
            )",
        );
        $this->db->query(
            "CREATE TABLE {$obserwacje} (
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
        foreach (['mcs_obserwacje', 'mcs_incydenty', 'mcs_enrichment_lms', 'mcs_sprawdz_pomiary'] as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        OpcjeMcs::resetuj();
        parent::tearDown();
    }

    public function testRegulaAKlientTrzySlabeKablemJedenIncydent(): void
    {
        $this->lms('203.0.113.10', 100, 'Jan Kowalski', 5);
        $model = model(SprawdzPomiaryModel::class);
        $model->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 7200)),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.10', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $wynik  = $serwis->alerty(self::TERAZ, new IncydentZapis($this->db));

        $this->assertSame(['klienci' => 1, 'sieci' => 0], $wynik);

        $w = $this->db->table('mcs_incydenty')->where('zrodlo', 'sprawdz_pomiary')->get()->getRowArray();
        $this->assertIsArray($w);
        $this->assertSame('klient', $w['podmiot_typ']);
        $this->assertSame('lms:100', $w['podmiot']);
        $this->assertSame('slaby_klient|lms:100|2026-W52', $w['klucz_dedupu']);
        $this->assertSame('low', $w['waga']);
        $this->assertSame('v1', $w['wersja_wagi']);
        $this->assertSame('other', $w['kategoria']);
        $this->assertSame('Słaba prędkość kablem: Jan Kowalski — 3 pomiary < 80% w 7 dni', $w['tytul']);
        $this->assertSame(gmdate('Y-m-d H:i:sP', self::TERAZ - 60), $w['ostatnio_widziane']);

        $payload = json_decode((string) $this->db->table('mcs_obserwacje')->where('incydent_id', (int) $w['id'])->get()->getRowArray()['payload_json'], true);
        $this->assertSame(['203.0.113.10'], $payload['ip']);
        $this->assertSame(3, $payload['liczba']);
        $this->assertSame(100, $payload['customer_id']);
        $this->assertSame(5, $payload['netid']);
        $this->assertSame('300/50', $payload['plan']);
        $this->assertEqualsWithDelta(11.0, (float) $payload['mediana_down'], 0.001);
        $this->assertEqualsWithDelta(5.0, (float) $payload['mediana_up'], 0.001);
        $this->assertSame([3, 2, 1], $payload['pomiary']);
    }

    public function testRegulaADwaSlabeBrakIncydentu(): void
    {
        $this->lms('203.0.113.10', 100, 'Jan Kowalski', 5);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $this->assertSame(['klienci' => 0, 'sieci' => 0], $serwis->alerty(self::TERAZ, new IncydentZapis($this->db)));
        $this->assertSame(0, $this->db->table('mcs_incydenty')->countAllResults());
    }

    public function testTrzySlabeWifiNigdyNieTworzaAleru(): void
    {
        $this->lms('203.0.113.10', 100, 'Jan Kowalski', 5);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 7200), 'wifi'),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600), 'wifi'),
            $this->wierszDb(3, '203.0.113.10', 11.0, 4.0, false, $this->czas(self::TERAZ - 60), 'wifi'),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $this->assertSame(['klienci' => 0, 'sieci' => 0], $serwis->alerty(self::TERAZ, new IncydentZapis($this->db)));
        $this->assertSame(0, $this->db->table('mcs_incydenty')->countAllResults());
    }

    public function testPomiarBezPlanuNieTworzyAlertu(): void
    {
        $this->lms('203.0.113.10', 100, 'Jan Kowalski', 5);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, null, $this->czas(self::TERAZ - 7200)),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, null, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.10', 11.0, 4.0, null, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $this->assertSame(['klienci' => 0, 'sieci' => 0], $serwis->alerty(self::TERAZ, new IncydentZapis($this->db)));
    }

    public function testPomiarSprzed8DniNieLiczonyDoRegulyA(): void
    {
        $this->lms('203.0.113.10', 100, 'Jan Kowalski', 5);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 8 * 86400)),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.10', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        // tylko 2 słabe w oknie 7 dni → brak progu 3
        $this->assertSame(['klienci' => 0, 'sieci' => 0], $serwis->alerty(self::TERAZ, new IncydentZapis($this->db)));
    }

    public function testKlientZDwomaIpJedenIncydentIPWBpayload(): void
    {
        $this->lms('203.0.113.10', 200, 'Anna Nowak', 5);
        $this->lms('203.0.113.11', 200, 'Anna Nowak', 5);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 7200)),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.11', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $wynik  = $serwis->alerty(self::TERAZ, new IncydentZapis($this->db));

        $this->assertSame(['klienci' => 1, 'sieci' => 0], $wynik);
        $w = $this->db->table('mcs_incydenty')->get()->getRowArray();
        $this->assertSame('lms:200', $w['podmiot']);
        $payload = json_decode((string) $this->db->table('mcs_obserwacje')->where('incydent_id', (int) $w['id'])->get()->getRowArray()['payload_json'], true);
        sort($payload['ip']);
        $this->assertSame(['203.0.113.10', '203.0.113.11'], $payload['ip']);
    }

    public function testBrakMapowaniaLmsPodmiotPoIp(): void
    {
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.99', 10.0, 5.0, false, $this->czas(self::TERAZ - 7200)),
            $this->wierszDb(2, '203.0.113.99', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.99', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $wynik  = $serwis->alerty(self::TERAZ, new IncydentZapis($this->db));

        $this->assertSame(['klienci' => 1, 'sieci' => 0], $wynik);
        $w = $this->db->table('mcs_incydenty')->get()->getRowArray();
        $this->assertSame('klient', $w['podmiot_typ']);
        $this->assertSame('ip:203.0.113.99', $w['podmiot']);
        $this->assertSame('slaby_klient|ip:203.0.113.99|2026-W52', $w['klucz_dedupu']);
        $this->assertSame('Słaba prędkość kablem: 203.0.113.99 — 3 pomiary < 80% w 7 dni', $w['tytul']);
    }

    public function testKluczDedupuTydzienWgWarszawy(): void
    {
        // 2026-12-20 23:30 UTC = 2026-12-21 00:30 w Warszawie (poniedziałek) → 2026-W52
        $teraz = strtotime('2026-12-20 23:30:00 UTC');
        $this->assertNotFalse($teraz);
        $wiersze = [
            $this->wierszReguly(1, '203.0.113.10', $this->czas($teraz - 3600)),
            $this->wierszReguly(2, '203.0.113.10', $this->czas($teraz - 7200)),
            $this->wierszReguly(3, '203.0.113.10', $this->czas($teraz - 60)),
        ];

        $dane1 = SprawdzPomiarySerwis::regulyAlertow($wiersze, $teraz);
        $dane2 = SprawdzPomiarySerwis::regulyAlertow($wiersze, $teraz);

        $this->assertCount(1, $dane1);
        $this->assertSame('slaby_klient|lms:100|2026-W52', $dane1[0]['klucz_dedupu']);
        // ten sam tydzień → ten sam klucz
        $this->assertSame($dane1[0]['klucz_dedupu'], $dane2[0]['klucz_dedupu']);
    }

    public function testRegulaBSiecTrzechRoznychKlientow(): void
    {
        $this->lms('203.0.113.10', 301, 'K1', 7);
        $this->lms('203.0.113.11', 302, 'K2', 7);
        $this->lms('203.0.113.12', 303, 'K3', 7);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 7200)),
            $this->wierszDb(2, '203.0.113.11', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.12', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $wynik  = $serwis->alerty(self::TERAZ, new IncydentZapis($this->db));

        $this->assertSame(['klienci' => 0, 'sieci' => 1], $wynik);
        $w = $this->db->table('mcs_incydenty')->get()->getRowArray();
        $this->assertSame('siec', $w['podmiot_typ']);
        $this->assertSame('netid:7', $w['podmiot']);
        $this->assertSame('slaba_siec|netid:7|2026-12-23', $w['klucz_dedupu']);
        $this->assertSame('medium', $w['waga']);
        $this->assertSame('Wielu klientów słabo w sieci #7: 3 klientów w 24 h', $w['tytul']);
        $payload = json_decode((string) $this->db->table('mcs_obserwacje')->where('incydent_id', (int) $w['id'])->get()->getRowArray()['payload_json'], true);
        $this->assertSame(7, $payload['netid']);
        $this->assertSame(3, $payload['klienci']);
        $this->assertSame(3, $payload['liczba']);
        $this->assertCount(3, $payload['ip']);
    }

    public function testRegulaBJedenKlientSprzed25hBrakAleru(): void
    {
        $this->lms('203.0.113.10', 301, 'K1', 7);
        $this->lms('203.0.113.11', 302, 'K2', 7);
        $this->lms('203.0.113.12', 303, 'K3', 7);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 25 * 3600)), // poza 24 h
            $this->wierszDb(2, '203.0.113.11', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.12', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        // w 24 h tylko 2 różnych klientów → brak progu 3
        $this->assertSame(['klienci' => 0, 'sieci' => 0], $serwis->alerty(self::TERAZ, new IncydentZapis($this->db)));
    }

    public function testRegulaBPomiaryBezNetidPominiete(): void
    {
        $this->lms('203.0.113.10', 301, 'K1', null);
        $this->lms('203.0.113.11', 302, 'K2', null);
        $this->lms('203.0.113.12', 303, 'K3', null);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 7200)),
            $this->wierszDb(2, '203.0.113.11', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.12', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $this->assertSame(['klienci' => 0, 'sieci' => 0], $serwis->alerty(self::TERAZ, new IncydentZapis($this->db)));
    }

    public function testWylacznikFalseZeroZapisow(): void
    {
        $model = $this->createMock(UstawieniaModel::class);
        $model->method('pobierzWiele')->willReturnCallback(
            static fn (array $klucze): array => array_intersect_key(
                ['mcs.sprawdzPomiary.alertyWlaczone' => 'nie'],
                array_flip($klucze)
            )
        );
        OpcjeMcs::ustawModel($model);

        $this->lms('203.0.113.10', 100, 'Jan Kowalski', 5);
        model(SprawdzPomiaryModel::class)->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 7200)),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.10', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);

        $zapis = new class ($this->db) extends IncydentZapis {
            /** @var list<array<string, mixed>> */
            public array $zapisane = [];

            public function zapiszWiele(array $wiersze, int $rozmiarPaczki = self::ROZMIAR_PACZKI): array
            {
                foreach ($wiersze as $w) {
                    $this->zapisane[] = $w;
                }

                return array_map(
                    static fn (array $w): array => ['incydent_id' => 1, 'obserwacja_id' => 1, 'utworzono_incydent' => true],
                    $wiersze
                );
            }
        };

        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $this->assertSame(['klienci' => 0, 'sieci' => 0], $serwis->alerty(self::TERAZ, $zapis));
        $this->assertSame([], $zapis->zapisane);
        $this->assertSame(0, $this->db->table('mcs_incydenty')->countAllResults());
    }

    public function testOkBoolFStringZPostgresLiczonyJakoSlaby(): void
    {
        $wiersze = [
            $this->wierszReguly(1, '203.0.113.10', $this->czas(self::TERAZ - 7200), 'f'),
            $this->wierszReguly(2, '203.0.113.10', $this->czas(self::TERAZ - 3600), 'f'),
            $this->wierszReguly(3, '203.0.113.10', $this->czas(self::TERAZ - 60), 'f'),
        ];

        $dane = SprawdzPomiarySerwis::regulyAlertow($wiersze, self::TERAZ);
        $this->assertCount(1, $dane);
        $this->assertSame('klient', $dane[0]['podmiot_typ']);
        $this->assertSame(3, $dane[0]['payload']['liczba']);
    }

    private function czas(int $ts): string
    {
        return gmdate('Y-m-d H:i:s', $ts) . '+00';
    }

    private function lms(string $ip, ?int $customerId, ?string $abonent, ?int $netid): void
    {
        $this->db->table('mcs_enrichment_lms')->insert([
            'ip'          => $ip,
            'customer_id' => $customerId,
            'abonent'     => $abonent,
            'netid'       => $netid,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function wierszDb(int $id, string $ip, float $down, float $up, mixed $ok, string $zmierzonoAt, ?string $envConn = 'cable'): array
    {
        return [
            'zrodlo_id'    => $id,
            'zmierzono_at' => $zmierzonoAt,
            'ip'           => $ip,
            'down_mbps'    => $down,
            'up_mbps'      => $up,
            'plan'         => '300/50',
            'pct_down'     => 50,
            'pct_up'       => 50,
            'ok'           => $ok,
            'env_conn'     => $envConn,
            'env_link'     => null,
            'env_quiet'    => null,
            'mobile'       => false,
            'report_id'    => null,
            'raw_json'     => null,
            'created_at'   => gmdate('Y-m-d H:i:s') . '+00',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function wierszReguly(int $id, string $ip, string $zmierzonoAt, mixed $ok = false, ?int $customerId = 100, ?string $abonent = 'Jan Kowalski', ?int $netid = 5): array
    {
        return [
            'zrodlo_id'    => $id,
            'zmierzono_at' => $zmierzonoAt,
            'ip'           => $ip,
            'down_mbps'    => 10.0,
            'up_mbps'      => 5.0,
            'plan'         => '300/50',
            'ok'           => $ok,
            'env_conn'     => 'cable',
            'customer_id'  => $customerId,
            'abonent'      => $abonent,
            'netid'        => $netid,
        ];
    }

    public function testAktywneAlertyWidoczneNaDashboardzie(): void
    {
        $model = model(SprawdzPomiaryModel::class);
        $model->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, $this->czas(self::TERAZ - 7200)),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, false, $this->czas(self::TERAZ - 3600)),
            $this->wierszDb(3, '203.0.113.10', 11.0, 4.0, false, $this->czas(self::TERAZ - 60)),
        ]);
        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $serwis->alerty(self::TERAZ, new IncydentZapis($this->db));

        $alerty = $serwis->aktywneAlerty(7, 50, self::TERAZ);
        $this->assertCount(1, $alerty);
        $this->assertSame('klient', $alerty[0]['podmiot_typ']);
        $this->assertSame('ip:203.0.113.10', $alerty[0]['podmiot']);
        $this->assertStringContainsString('Słaba prędkość kablem', $alerty[0]['tytul']);

        // po 8 dniach alert wygasa z listy
        $this->assertSame([], $serwis->aktywneAlerty(7, 50, self::TERAZ + 8 * 86400));

        $html = view('dashboard/pomiary', [
            'title' => 'Pomiary', 'navAktywny' => 'pomiary', 'email' => 'op@example.com', 'rola' => 'operator',
            'flashBlad' => null, 'flashOk' => null,
            'filtry' => ['okno' => 30, 'ip' => '', 'tylko_slabe' => false],
            'kpi' => [], 'lista' => [], 'alerty' => $alerty,
        ]);
        $this->assertStringContainsString('Aktywne alerty (7 dni)', $html);
        $this->assertStringContainsString('Słaba prędkość kablem', $html);
        $this->assertStringContainsString('ip/203.0.113.10', $html);
    }
}
