<?php

use App\Libraries\Enrichment\SprawdzPomiarySerwis;
use App\Models\SprawdzPomiaryModel;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class SprawdzPomiarySerwisTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    private const URL   = 'https://sprawdz.example.com/api/pomiary';
    private const TOKEN = 'test-token-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';

    protected function setUp(): void
    {
        parent::setUp();

        $pomiary = $this->db->prefixTable('mcs_sprawdz_pomiary');
        $lms     = $this->db->prefixTable('mcs_enrichment_lms');
        $this->db->query("DROP TABLE IF EXISTS {$pomiary}");
        $this->db->query("DROP TABLE IF EXISTS {$lms}");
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
    }

    protected function tearDown(): void
    {
        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('mcs_sprawdz_pomiary'));
        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('mcs_enrichment_lms'));
        parent::tearDown();
    }

    public function testSyncApiZapisujePomiary(): void
    {
        $serwis = $this->serwisApi(function (string $method, string $url, array $headers): array {
            $this->assertSame('GET', $method);
            $this->assertStringContainsString('od=0', $url);
            $this->assertStringContainsString('limit=1000', $url);
            $this->assertContains('Authorization: Bearer ' . self::TOKEN, $headers);

            return $this->odpowiedz([
                'ok'          => true,
                'ostatnie_id' => 2,
                'pomiary'     => [
                    $this->wierszApi(1, '203.0.113.10', 300.5, 50.0, '300/50', 100, 100, true, 'cable', 'ab12cd34ef56ab78cd90ef12ab34cd56'),
                    $this->wierszApi(2, '203.0.113.11', 12.0, 5.0, '300/50', 4, 10, false, 'wifi', null),
                ],
            ]);
        });

        $this->assertSame('api', $serwis->tryb());
        $wynik = $serwis->sync();
        $this->assertTrue($wynik['ok']);
        $this->assertSame('api', $wynik['tryb']);
        $this->assertSame(2, $wynik['zapisano']);
        $this->assertSame(0, $wynik['pominieto']);

        $model = model(SprawdzPomiaryModel::class);
        $this->assertSame(2, $model->countAllResults());
        $w = $model->find(1);
        $this->assertSame('203.0.113.10', $w['ip']);
        $this->assertEqualsWithDelta(300.5, (float) $w['down_mbps'], 0.001);
        $this->assertSame('300/50', $w['plan']);
        $this->assertSame('ab12cd34ef56ab78cd90ef12ab34cd56', $w['report_id']);
        $this->assertStringContainsString('2026-', (string) $w['zmierzono_at']);
    }

    public function testDrugiSyncNieDublujeINadpisuje(): void
    {
        $licznik = 0;
        $serwis   = $this->serwisApi(function (string $method, string $url) use (&$licznik): array {
            $licznik++;
            $od = (int) (preg_match('/od=(\d+)/', $url, $m) ? $m[1] : 0);

            return $this->odpowiedz([
                'ok'          => true,
                'ostatnie_id' => 1,
                'pomiary'     => [$this->wierszApi(1, '203.0.113.10', $licznik === 1 ? 100.0 : 200.0, 50.0)],
            ]);
        });

        $this->assertTrue($serwis->sync()['ok']);
        $wynik2 = $serwis->sync();
        $this->assertTrue($wynik2['ok']);
        $this->assertSame(2, $licznik);

        $model = model(SprawdzPomiaryModel::class);
        $this->assertSame(1, $model->countAllResults());
        $this->assertEqualsWithDelta(200.0, (float) $model->find(1)['down_mbps'], 0.001);
    }

    public function testStronicowanieDwieStrony(): void
    {
        $odOdebrane = [];
        $serwis     = $this->serwisApi(function (string $method, string $url) use (&$odOdebrane): array {
            preg_match('/od=(\d+)/', $url, $m);
            $od = (int) $m[1];
            $odOdebrane[] = $od;
            if ($od === 0) {
                $pomiary = [];
                for ($i = 1; $i <= 1000; $i++) {
                    $pomiary[] = $this->wierszApi($i, '203.0.113.' . ($i % 250 + 1), 100.0, 10.0);
                }

                return $this->odpowiedz(['ok' => true, 'ostatnie_id' => 1000, 'pomiary' => $pomiary]);
            }

            return $this->odpowiedz([
                'ok'          => true,
                'ostatnie_id' => 1002,
                'pomiary'     => [
                    $this->wierszApi(1001, '203.0.113.10', 100.0, 10.0),
                    $this->wierszApi(1002, '203.0.113.11', 100.0, 10.0),
                ],
            ]);
        });

        $wynik = $serwis->sync();
        $this->assertTrue($wynik['ok']);
        $this->assertSame(1002, $wynik['zapisano']);
        $this->assertSame([0, 1000], $odOdebrane);
        $this->assertSame(1002, model(SprawdzPomiaryModel::class)->countAllResults());
    }

    public function testSmiecioweWierszePominiete(): void
    {
        $serwis = $this->serwisApi(fn (): array => $this->odpowiedz([
            'ok'          => true,
            'ostatnie_id' => 1,
            'pomiary'     => [
                $this->wierszApi(1, '203.0.113.10', 100.0, 10.0),
                ['id' => 0, 'client_ip' => '203.0.113.11', 'down_mbps' => 1, 'up_mbps' => 1, 'created' => '2026-12-18T10:00:00+00:00'],
                ['id' => 3, 'client_ip' => 'nie-ip', 'down_mbps' => 1, 'up_mbps' => 1, 'created' => '2026-12-18T10:00:00+00:00'],
                ['id' => 4, 'client_ip' => '203.0.113.12', 'down_mbps' => 'dużo', 'up_mbps' => 1, 'created' => '2026-12-18T10:00:00+00:00'],
                ['id' => 5, 'client_ip' => '203.0.113.13', 'down_mbps' => 1, 'up_mbps' => 1, 'created' => 'nie-czas'],
            ],
        ]));

        $wynik = $serwis->sync();
        $this->assertTrue($wynik['ok']);
        $this->assertSame(1, $wynik['zapisano']);
        $this->assertSame(4, $wynik['pominieto']);
        $this->assertSame(1, model(SprawdzPomiaryModel::class)->countAllResults());
    }

    public function testHttp401BladBezTokenu(): void
    {
        $serwis = $this->serwisApi(fn (): array => [
            'ok'        => false,
            'http_code' => 401,
            'data'      => ['blad' => 'HTTP 401'],
            'error'     => 'HTTP 401',
            'raw_body'  => '',
        ]);

        $wynik = $serwis->sync();
        $this->assertFalse($wynik['ok']);
        $this->assertSame('api', $wynik['tryb']);
        $this->assertSame('HTTP 401', (string) $wynik['blad']);
        $json = (string) json_encode($wynik);
        $this->assertStringNotContainsString(self::TOKEN, $json);
        $this->assertStringNotContainsString('Bearer', $json);
    }

    public function testBrakKonfiguracji(): void
    {
        $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', '', null, null);
        $this->assertSame('brak_konfiguracji', $serwis->tryb());
        $wynik = $serwis->sync();
        $this->assertFalse($wynik['ok']);
        $this->assertSame('brak_konfiguracji', $wynik['tryb']);
        $this->assertStringContainsString('Pomiary klientów → Połączenie', (string) $wynik['blad']);
    }

    public function testFixtureTryb(): void
    {
        $plik = sys_get_temp_dir() . '/mcs-pomiary-' . uniqid('', true) . '.json';
        file_put_contents($plik, (string) json_encode([
            'ok'          => true,
            'ostatnie_id' => 7,
            'pomiary'     => [$this->wierszApi(7, '203.0.113.20', 250.0, 40.0, '300/50', 83, 80, true)],
        ]));

        try {
            $serwis = new SprawdzPomiarySerwis(model(SprawdzPomiaryModel::class), '', '', $plik, null, null);
            $this->assertSame('fixture', $serwis->tryb());
            $wynik = $serwis->sync();
            $this->assertTrue($wynik['ok']);
            $this->assertSame('fixture', $wynik['tryb']);
            $this->assertSame(1, $wynik['zapisano']);
            $this->assertSame(7, model(SprawdzPomiaryModel::class)->find(7)['zrodlo_id']);
        } finally {
            unlink($plik);
        }
    }

    public function testKpiIMediana(): void
    {
        $model = model(SprawdzPomiaryModel::class);
        $model->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 100.0, 20.0, true, gmdate('Y-m-d H:i:s') . '+00'),
            $this->wierszDb(2, '203.0.113.11', 200.0, 40.0, false, gmdate('Y-m-d H:i:s') . '+00'),
            $this->wierszDb(3, '203.0.113.12', 300.0, 60.0, null, gmdate('Y-m-d H:i:s') . '+00'),
            // stary — poza oknem 30 dni
            $this->wierszDb(4, '203.0.113.13', 9999.0, 999.0, true, gmdate('Y-m-d H:i:s', time() - 40 * 86400) . '+00'),
        ]);

        $serwis    = $this->serwisApi(fn (): array => $this->odpowiedz(['ok' => true, 'pomiary' => []]));
        $zapytania = [];
        $listener  = static function ($q) use (&$zapytania): void {
            $zapytania[] = $q->getQuery();
        };
        Events::on('DBQuery', $listener);
        try {
            $kpi = $serwis->kpi(SprawdzPomiarySerwis::parsujFiltry(['okno' => '30']));
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
        $sql = implode("\n", $zapytania);

        $this->assertSame(30, $kpi['okno_dni']);
        $this->assertSame(3, $kpi['liczba_pomiarow']);
        $this->assertSame(3, $kpi['liczba_ip']);
        $this->assertSame(1, $kpi['liczba_ok']);
        $this->assertSame(1, $kpi['liczba_slabe']);
        $this->assertSame(1, $kpi['liczba_bez_planu']);
        $this->assertEqualsWithDelta(200.0, (float) $kpi['mediana_down'], 0.001);
        $this->assertEqualsWithDelta(40.0, (float) $kpi['mediana_up'], 0.001);
        $this->assertStringContainsString('ok IS TRUE', $sql);
        $this->assertStringContainsString('ok IS FALSE', $sql);
        $this->assertStringNotContainsString('CAST(ok AS INTEGER)', $sql);
        $this->assertStringContainsString('LIMIT 20000', $sql);

        // mediana parzysta: okno 90 łapie też wiersz sprzed 40 dni → [100,200,300,400,9999] → mediana 300
        $model->upsertWiele([$this->wierszDb(5, '203.0.113.14', 400.0, 80.0, true, gmdate('Y-m-d H:i:s') . '+00')]);
        $kpiAll = $serwis->kpi(SprawdzPomiarySerwis::parsujFiltry(['okno' => '90']));
        $this->assertSame(5, $kpiAll['liczba_pomiarow']);
        $this->assertEqualsWithDelta(300.0, (float) $kpiAll['mediana_down'], 0.001);
    }

    public function testListaZJoinLmsIFiltrami(): void
    {
        $model = model(SprawdzPomiaryModel::class);
        $model->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 100.0, 20.0, true, gmdate('Y-m-d H:i:s', time() - 3600) . '+00'),
            $this->wierszDb(2, '203.0.113.11', 10.0, 5.0, false, gmdate('Y-m-d H:i:s') . '+00'),
        ]);
        $this->db->table('mcs_enrichment_lms')->insert([
            'ip'          => '203.0.113.10',
            'abonent'     => 'Jan Kowalski',
            'komputer'    => 'komp-1',
            'customer_id' => 555,
        ]);

        $serwis = $this->serwisApi(fn (): array => $this->odpowiedz(['ok' => true, 'pomiary' => []]));

        $lista = $serwis->lista(SprawdzPomiarySerwis::parsujFiltry([]));
        $this->assertCount(2, $lista);
        $this->assertSame(2, (int) $lista[0]['zrodlo_id']); // najnowszy pierwszy
        $this->assertSame('Jan Kowalski', $lista[1]['abonent']);
        $this->assertSame('komp-1', $lista[1]['komputer']);
        $this->assertSame(555, (int) $lista[1]['customer_id']);

        $poIp = $serwis->lista(SprawdzPomiarySerwis::parsujFiltry(['ip' => '113.11']));
        $this->assertCount(1, $poIp);
        $this->assertSame(2, (int) $poIp[0]['zrodlo_id']);

        $slabe = $serwis->lista(SprawdzPomiarySerwis::parsujFiltry(['tylko_slabe' => '1']));
        $this->assertCount(1, $slabe);
        $this->assertSame(2, (int) $slabe[0]['zrodlo_id']);
        $sql = $this->db->getLastQuery()->getQuery();
        $this->assertStringContainsString('p.ok IS FALSE', $sql);
        $this->assertStringNotContainsString('CAST(p.ok AS INTEGER)', $sql);
    }

    public function testRetencjaUsuwaStareWiersze(): void
    {
        $model = model(SprawdzPomiaryModel::class);
        $model->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 100.0, 20.0, true, gmdate('Y-m-d H:i:s', time() - 400 * 86400) . '+00'),
            $this->wierszDb(2, '203.0.113.11', 100.0, 20.0, true, gmdate('Y-m-d H:i:s') . '+00'),
        ]);

        $serwis = $this->serwisApi(fn (): array => $this->odpowiedz(['ok' => true, 'pomiary' => []]));
        $wynik  = $serwis->sync();
        $this->assertTrue($wynik['ok']);

        $this->assertSame(1, $model->countAllResults());
        $this->assertSame(2, (int) $model->find(2)['zrodlo_id']);
    }

    public function testNieprawidlowaRetencjaEnvWstrzymujeSyncBezUsuwaniaDanych(): void
    {
        $model = model(SprawdzPomiaryModel::class);
        $model->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 100.0, 20.0, true, gmdate('Y-m-d H:i:s', time() - 400 * 86400) . '+00'),
            $this->wierszDb(2, '203.0.113.11', 100.0, 20.0, true, gmdate('Y-m-d H:i:s') . '+00'),
        ]);

        $zapytania = 0;
        $serwis    = $this->serwisApi(function () use (&$zapytania): array {
            $zapytania++;

            return $this->odpowiedz(['ok' => true, 'pomiary' => []]);
        });

        $klucz = 'mcs.sprawdzPomiary.retencjaDni';
        $kopia = [
            'env'    => $_ENV[$klucz] ?? null,
            'server' => $_SERVER[$klucz] ?? null,
            'getenv' => getenv($klucz),
        ];

        try {
            foreach (['', 'abc', '-1', '0', '29', '3651'] as $wartosc) {
                $_ENV[$klucz]    = $wartosc;
                $_SERVER[$klucz] = $wartosc;
                putenv($klucz . '=' . $wartosc);

                $wynik = $serwis->sync();
                $this->assertFalse($wynik['ok'], $wartosc);
                $this->assertSame(0, $wynik['zapisano'], $wartosc);
                $this->assertStringContainsString($klucz, $wynik['blad'], $wartosc);
                $this->assertSame(2, $model->countAllResults(), $wartosc);
            }
            $this->assertSame(0, $zapytania);
        } finally {
            if ($kopia['env'] === null) {
                unset($_ENV[$klucz]);
            } else {
                $_ENV[$klucz] = $kopia['env'];
            }
            if ($kopia['server'] === null) {
                unset($_SERVER[$klucz]);
            } else {
                $_SERVER[$klucz] = $kopia['server'];
            }
            putenv($kopia['getenv'] === false ? $klucz : $klucz . '=' . $kopia['getenv']);
        }
    }

    public function testOpisPolaczeniaNieZawieraTokenu(): void
    {
        $serwis = $this->serwisApi(fn (): array => $this->odpowiedz(['ok' => true, 'pomiary' => []]));
        $opis   = $serwis->opisPolaczenia();
        $this->assertSame('api', $opis['tryb_aktywny']);
        $json = (string) json_encode($opis, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('ustawiony', $json);
        $this->assertStringNotContainsString(self::TOKEN, $json);
        $this->assertStringContainsString('sprawdz.example.com', $opis['skrot']);
    }

    public function testWgPolaczenia(): void
    {
        $model = model(SprawdzPomiaryModel::class);
        $model->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 100.0, 20.0, true, gmdate('Y-m-d H:i:s') . '+00', 'cable'),
            $this->wierszDb(2, '203.0.113.11', 10.0, 5.0, false, gmdate('Y-m-d H:i:s') . '+00', 'cable'),
            $this->wierszDb(3, '203.0.113.12', 20.0, 4.0, false, gmdate('Y-m-d H:i:s') . '+00', 'wifi'),
            $this->wierszDb(4, '203.0.113.13', 50.0, 10.0, null, gmdate('Y-m-d H:i:s') . '+00', 'wifi'),
            $this->wierszDb(5, '203.0.113.14', 300.0, 60.0, true, gmdate('Y-m-d H:i:s') . '+00', null),
        ]);

        $serwis = $this->serwisApi(fn (): array => $this->odpowiedz(['ok' => true, 'pomiary' => []]));
        $wg     = $serwis->wgPolaczenia(SprawdzPomiarySerwis::parsujFiltry([]));

        $this->assertCount(3, $wg);
        // kolejność: cable, wifi, nieznane
        $this->assertSame('cable', $wg[0]['env_conn']);
        $this->assertSame('kabel', $wg[0]['etykieta']);
        $this->assertSame('wifi', $wg[1]['env_conn']);
        $this->assertSame('Wi-Fi', $wg[1]['etykieta']);
        $this->assertSame('nieznane', $wg[2]['env_conn']);

        $this->assertSame(2, $wg[0]['liczba']);
        $this->assertSame(2, $wg[0]['z_planem']);
        $this->assertSame(1, $wg[0]['slabe']);
        $this->assertEqualsWithDelta(50.0, (float) $wg[0]['pct_slabych'], 0.001);
        $this->assertEqualsWithDelta(55.0, (float) $wg[0]['med_down'], 0.001);
        $this->assertEqualsWithDelta(12.5, (float) $wg[0]['med_up'], 0.001);

        // wifi: pomiar bez planu (ok null) nie wchodzi do mianownika %
        $this->assertSame(2, $wg[1]['liczba']);
        $this->assertSame(1, $wg[1]['z_planem']);
        $this->assertSame(1, $wg[1]['slabe']);
        $this->assertEqualsWithDelta(100.0, (float) $wg[1]['pct_slabych'], 0.001);
        $this->assertEqualsWithDelta(35.0, (float) $wg[1]['med_down'], 0.001);
        $this->assertEqualsWithDelta(7.0, (float) $wg[1]['med_up'], 0.001);

        $this->assertSame(1, $wg[2]['liczba']);
        $this->assertSame(0, $wg[2]['slabe']);
        $this->assertEqualsWithDelta(0.0, (float) $wg[2]['pct_slabych'], 0.001);

        // pusta grupa (brak wifi po filtrze) znika
        $wgIp = $serwis->wgPolaczenia(SprawdzPomiarySerwis::parsujFiltry(['ip' => '113.1']));
        $klucze = array_column($wgIp, 'env_conn');
        $this->assertSame(['cable', 'wifi', 'nieznane'], $klucze);
        $wgTylko = $serwis->wgPolaczenia(SprawdzPomiarySerwis::parsujFiltry(['ip' => '113.13']));
        $this->assertCount(1, $wgTylko);
        $this->assertSame('wifi', $wgTylko[0]['env_conn']);
        $this->assertSame(0, $wgTylko[0]['z_planem']);
        $this->assertNull($wgTylko[0]['pct_slabych']); // bez planu → null pct
    }

    public function testSlabeKablem(): void
    {
        $model = model(SprawdzPomiaryModel::class);
        $model->upsertWiele([
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, gmdate('Y-m-d H:i:s') . '+00', 'cable'),
            $this->wierszDb(2, '203.0.113.10', 12.0, 6.0, false, gmdate('Y-m-d H:i:s') . '+00', 'cable'),
            $this->wierszDb(3, '203.0.113.11', 15.0, 7.0, false, gmdate('Y-m-d H:i:s') . '+00', 'cable'),
            $this->wierszDb(4, '203.0.113.11', 300.0, 60.0, true, gmdate('Y-m-d H:i:s') . '+00', 'cable'),
            $this->wierszDb(5, '203.0.113.12', 8.0, 4.0, false, gmdate('Y-m-d H:i:s') . '+00', 'cable'),
            $this->wierszDb(6, '203.0.113.10', 9.0, 3.0, false, gmdate('Y-m-d H:i:s') . '+00', 'wifi'),   // wifi — pominięte
            $this->wierszDb(7, '203.0.113.13', 9.0, 3.0, null, gmdate('Y-m-d H:i:s') . '+00', 'cable'),   // bez planu — pominięte
            $this->wierszDb(8, '198.51.100.20', 9.0, 3.0, false, gmdate('Y-m-d H:i:s') . '+00', 'cable'),
        ]);
        $lms = $this->db->table('mcs_enrichment_lms');
        $lms->insert(['ip' => '203.0.113.10', 'netid' => 5, 'customer_id' => 100]);
        $lms->insert(['ip' => '203.0.113.11', 'netid' => 5, 'customer_id' => 101]);
        $lms->insert(['ip' => '198.51.100.20', 'netid' => null, 'customer_id' => null]);

        $serwis = $this->serwisApi(fn (): array => $this->odpowiedz(['ok' => true, 'pomiary' => []]));
        $wynik  = $serwis->slabeKablem(SprawdzPomiarySerwis::parsujFiltry([]));

        // sieci: sort malejąco po slabe → netid 5 (3 słabe) przed „bez mapowania” (1) przed 81.0/24? .81 też brak netid? ma netid null → grupa brak
        $this->assertCount(2, $wynik['sieci']);
        $this->assertSame(5, $wynik['sieci'][0]['netid']);
        $this->assertSame(4, $wynik['sieci'][0]['liczba']);
        $this->assertSame(3, $wynik['sieci'][0]['slabe']);
        $this->assertEqualsWithDelta(75.0, (float) $wynik['sieci'][0]['pct_slabych'], 0.001);
        $this->assertSame(2, $wynik['sieci'][0]['klienci_slabi']); // customer 100 i 101
        $this->assertNull($wynik['sieci'][1]['netid']);
        $this->assertSame(2, $wynik['sieci'][1]['liczba']); // .12 i .81.20 — obie bez netid
        $this->assertSame(2, $wynik['sieci'][1]['slabe']);
        $this->assertSame(2, $wynik['sieci'][1]['klienci_slabi']); // po ip (customer_id null)

        // prefiksy: /24
        $this->assertCount(2, $wynik['prefiksy']);
        $this->assertSame('203.0.113.0/24', $wynik['prefiksy'][0]['prefiks']);
        $this->assertSame(5, $wynik['prefiksy'][0]['liczba']);
        $this->assertSame(4, $wynik['prefiksy'][0]['slabe']);
        $this->assertEqualsWithDelta(80.0, (float) $wynik['prefiksy'][0]['pct_slabych'], 0.001);
        $this->assertSame('198.51.100.0/24', $wynik['prefiksy'][1]['prefiks']);

        // limit
        $ograniczone = $serwis->slabeKablem(SprawdzPomiarySerwis::parsujFiltry([]), 1);
        $this->assertCount(1, $ograniczone['sieci']);
        $this->assertCount(1, $ograniczone['prefiksy']);

        // filtr ip
        $poIp = $serwis->slabeKablem(SprawdzPomiarySerwis::parsujFiltry(['ip' => '100.20']));
        $this->assertCount(1, $poIp['prefiksy']);
        $this->assertSame('198.51.100.0/24', $poIp['prefiksy'][0]['prefiks']);
    }

    public function testTrendTygodniowy(): void
    {
        $model  = model(SprawdzPomiaryModel::class);
        $teraz  = strtotime('2026-12-31 12:00:00 UTC'); // w Warszawie 13:00, tydzień 2026-W53
        $model->upsertWiele([
            // 2026-12-20 23:30 UTC = 2026-12-21 00:30 w Warszawie (poniedziałek) → 2026-W52
            $this->wierszDb(1, '203.0.113.10', 10.0, 5.0, false, '2026-12-20 23:30:00+00'),
            $this->wierszDb(2, '203.0.113.11', 300.0, 60.0, true, '2026-12-22 10:00:00+00'),
            // za stary — poza 12 tygodniami (W40 < W42)
            $this->wierszDb(3, '203.0.113.12', 999.0, 99.0, true, '2026-10-01 10:00:00+00'),
        ]);

        $serwis = $this->serwisApi(fn (): array => $this->odpowiedz(['ok' => true, 'pomiary' => []]));
        $trend  = $serwis->trendTygodniowy(SprawdzPomiarySerwis::parsujFiltry(['okno' => '30']), $teraz);

        $this->assertCount(12, $trend);
        // kolejność rosnąco, ostatni to bieżący tydzień
        $this->assertSame('2026-W53', $trend[11]['tydzien']);
        $this->assertSame('2026-12-28', $trend[11]['od']);
        $this->assertSame(0, $trend[11]['liczba']);
        $this->assertNull($trend[11]['pct_slabych']);
        $this->assertNull($trend[11]['med_down']);

        $w52 = $trend[10];
        $this->assertSame('2026-W52', $w52['tydzien']);
        $this->assertSame('2026-12-21', $w52['od']);
        $this->assertSame(2, $w52['liczba']);
        $this->assertSame(2, $w52['z_planem']);
        $this->assertSame(1, $w52['slabe']);
        $this->assertEqualsWithDelta(50.0, (float) $w52['pct_slabych'], 0.001);
        $this->assertEqualsWithDelta(155.0, (float) $w52['med_down'], 0.001);
        $this->assertEqualsWithDelta(32.5, (float) $w52['med_up'], 0.001);

        // puste tygodnie zerami
        $this->assertSame(0, $trend[0]['liczba']);
        $this->assertSame('2026-W42', $trend[0]['tydzien']);

        // okno 90 → 13 tygodni
        $trend13 = $serwis->trendTygodniowy(SprawdzPomiarySerwis::parsujFiltry(['okno' => '90']), $teraz);
        $this->assertCount(13, $trend13);

        // tylko_slabe: w W52 zostaje tylko słaby pomiar
        $trendSlabe = $serwis->trendTygodniowy(SprawdzPomiarySerwis::parsujFiltry(['tylko_slabe' => '1']), $teraz);
        $this->assertSame(1, $trendSlabe[10]['liczba']);
        $this->assertSame(1, $trendSlabe[10]['slabe']);
        $this->assertEqualsWithDelta(100.0, (float) $trendSlabe[10]['pct_slabych'], 0.001);
    }

    /**
     * @return array{ok:bool,http_code:int,data:?array,error:string,raw_body:string}
     */
    private function odpowiedz(array $dane): array
    {
        return [
            'ok'        => true,
            'http_code' => 200,
            'data'      => $dane,
            'error'     => '',
            'raw_body'  => (string) json_encode($dane),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function wierszApi(
        int $id,
        string $ip,
        float $down,
        float $up,
        ?string $plan = null,
        ?int $pctDown = null,
        ?int $pctUp = null,
        ?bool $ok = null,
        ?string $envConn = null,
        ?string $reportId = null,
    ): array {
        return [
            'id'         => $id,
            'created'    => gmdate('c'),
            'client_ip'  => $ip,
            'down_mbps'  => $down,
            'up_mbps'    => $up,
            'down_ms'    => 12,
            'up_ms'      => 30,
            'down_bytes' => 1000,
            'up_bytes'   => 500,
            'plan'       => $plan,
            'pct_down'   => $pctDown,
            'pct_up'     => $pctUp,
            'ok'         => $ok,
            'env_conn'   => $envConn,
            'env_link'   => '1000',
            'env_quiet'  => 'tak',
            'diag'       => null,
            'report_id'  => $reportId,
            'mobile'     => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function wierszDb(int $id, string $ip, float $down, float $up, ?bool $ok, string $zmierzonoAt, ?string $envConn = 'cable'): array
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

    private function serwisApi(?callable $httpFn): SprawdzPomiarySerwis
    {
        return new SprawdzPomiarySerwis(
            model(SprawdzPomiaryModel::class),
            self::URL,
            self::TOKEN,
            '',
            null,
            $httpFn,
        );
    }

    public function testSyncMapujeCzasReakcjiIStabilnosc(): void
    {
        $serwis = $this->serwisApi(function (): array {
            $a = $this->wierszApi(1, '203.0.113.10', 280.0, 300.0);
            $a += ['lat_idle_ms' => 4.44, 'lat_down_ms' => 38, 'lat_up_ms' => 12.6, 'jitter_ms' => 2.3, 'przerwy' => 1, 'proby' => 150];
            $b = $this->wierszApi(2, '203.0.113.11', 100.0, 50.0);
            $b += ['lat_idle_ms' => 'x', 'lat_down_ms' => -5, 'przerwy' => 99999];

            return $this->odpowiedz(['ok' => true, 'pomiary' => [$a, $b]]);
        });
        $this->assertTrue($serwis->sync()['ok']);

        $model = model(SprawdzPomiaryModel::class);
        $w1 = $model->find(1);
        $this->assertEqualsWithDelta(4.4, (float) $w1['lat_idle_ms'], 0.001);
        $this->assertEqualsWithDelta(38.0, (float) $w1['lat_down_ms'], 0.001);
        $this->assertEqualsWithDelta(12.6, (float) $w1['lat_up_ms'], 0.001);
        $this->assertEqualsWithDelta(2.3, (float) $w1['jitter_ms'], 0.001);
        $this->assertSame(1, (int) $w1['przerwy']);
        $this->assertSame(150, (int) $w1['proby']);

        // śmieci i wartości poza zakresem → NULL, wiersz zapisany
        $w2 = $model->find(2);
        $this->assertNull($w2['lat_idle_ms']);
        $this->assertNull($w2['lat_down_ms']);
        $this->assertNull($w2['przerwy']);
    }

    public function testWgGodziny(): void
    {
        $model = model(SprawdzPomiaryModel::class);
        $tz    = new \DateTimeZone('Europe/Warsaw');
        // dzisiejsza 21:15 w Warszawie (w oknie 30 dni), zapis w UTC
        $wieczor = (new \DateTimeImmutable('today 21:15', $tz))->modify('-1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') . '+00';
        $rano    = (new \DateTimeImmutable('today 08:05', $tz))->modify('-1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') . '+00';

        $a = $this->wierszDb(1, '203.0.113.10', 100.0, 20.0, false, $wieczor) + ['lat_idle_ms' => 5.0, 'lat_down_ms' => 85.0, 'lat_up_ms' => 20.0];
        $b = $this->wierszDb(2, '203.0.113.11', 300.0, 60.0, true, $wieczor) + ['lat_idle_ms' => 5.0, 'lat_down_ms' => 15.0, 'lat_up_ms' => null];
        $c = $this->wierszDb(3, '203.0.113.12', 290.0, 55.0, true, $rano);
        $model->upsertWiele([$a, $b, $c]);

        $serwis = $this->serwisApi(fn (): array => $this->odpowiedz(['ok' => true, 'pomiary' => []]));
        $g      = $serwis->wgGodziny(SprawdzPomiarySerwis::parsujFiltry(['okno' => '30']));

        $this->assertCount(24, $g);
        $this->assertSame(21, $g[21]['godzina']);
        $this->assertSame(2, $g[21]['liczba']);
        $this->assertSame(1, $g[21]['slabe']);
        $this->assertEqualsWithDelta(50.0, (float) $g[21]['pct_slabych'], 0.001);
        $this->assertEqualsWithDelta(200.0, (float) $g[21]['med_down'], 0.001);
        // wzrosty: 80 i 10 → mediana 45
        $this->assertEqualsWithDelta(45.0, (float) $g[21]['med_wzrost_ms'], 0.001);

        $this->assertSame(1, $g[8]['liczba']);
        $this->assertNull($g[8]['med_wzrost_ms']);
        $this->assertSame(0, $g[3]['liczba']);
        $this->assertNull($g[3]['pct_slabych']);
    }

    public function testOkBoolPostgresISqlite(): void
    {
        $this->assertTrue(SprawdzPomiarySerwis::okBool('t'));
        $this->assertTrue(SprawdzPomiarySerwis::okBool(true));
        $this->assertTrue(SprawdzPomiarySerwis::okBool(1));
        $this->assertTrue(SprawdzPomiarySerwis::okBool('1'));
        $this->assertFalse(SprawdzPomiarySerwis::okBool('f'));
        $this->assertFalse(SprawdzPomiarySerwis::okBool(false));
        $this->assertFalse(SprawdzPomiarySerwis::okBool(0));
        $this->assertFalse(SprawdzPomiarySerwis::okBool('0'));
        $this->assertNull(SprawdzPomiarySerwis::okBool(null));
        $this->assertNull(SprawdzPomiarySerwis::okBool(''));
    }
}
