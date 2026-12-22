<?php

use App\Libraries\IncydentZapis;
use App\Libraries\OpcjeMcs;
use App\Libraries\Siec\AsMatcher;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use McsPluginy\siec_skan\Serwis;
use McsPluginy\siec_skan\SkanerUslug;

/**
 * siec_skan na SQLite: skan porcjami z kursorem (kursor_ip / przebieg_od).
 * Wstrzyknięty skaner z transportem (ścieżka sekwencyjna), zegar i lista IP.
 *
 * @internal
 */
final class SiecSkanPorcjeTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    private const TABELE = ['mcs_obserwacje', 'mcs_incydenty', 'mcs_siec_skan_historia', 'mcs_siec_skan_wyniki', 'mcs_siec_skan_stan', 'mcs_ustawienia'];

    protected function setUp(): void
    {
        parent::setUp();

        // Izolacja od stanu statycznego OpcjeMcs zostawionego przez inne testy.
        OpcjeMcs::ustawModel(null);

        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        $p = fn (string $t): string => $this->db->prefixTable($t);
        $this->db->query(
            "CREATE TABLE {$p('mcs_incydenty')} (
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
            "CREATE TABLE {$p('mcs_obserwacje')} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                incydent_id INTEGER NOT NULL,
                import_id INTEGER NULL,
                zaobserwowano_at TEXT NOT NULL,
                payload_json TEXT NULL,
                id_w_zrodle TEXT NULL
            )",
        );
        $this->db->query(
            "CREATE TABLE {$p('mcs_siec_skan_stan')} (
                id INTEGER PRIMARY KEY,
                ostatnia_proba_at TEXT NULL,
                ostatnie_ok_at TEXT NULL,
                nastepne_po TEXT NULL,
                bledy_z_rzedu INTEGER NOT NULL DEFAULT 0,
                ostatni_blad TEXT NULL,
                ostatni_blad_at TEXT NULL,
                wynik TEXT NOT NULL DEFAULT 'brak',
                wynik_at TEXT NULL,
                wykrycia INTEGER NOT NULL DEFAULT 0,
                sprawdzone INTEGER NOT NULL DEFAULT 0,
                kursor_ip TEXT NULL,
                przebieg_od TEXT NULL
            )",
        );
        $this->db->table('mcs_siec_skan_stan')->insert(['id' => 1]);
        $this->db->query(
            "CREATE TABLE {$p('mcs_siec_skan_wyniki')} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ip TEXT NOT NULL,
                usluga TEXT NOT NULL,
                otwarta BOOLEAN NOT NULL DEFAULT 0,
                szczegoly TEXT NOT NULL DEFAULT '',
                incydent_id INTEGER NULL,
                sprawdzone_at TEXT NULL,
                UNIQUE (ip, usluga)
            )",
        );
        $this->db->query(
            "CREATE TABLE {$p('mcs_siec_skan_historia')} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                started_at TEXT NOT NULL,
                zakonczono TEXT NULL,
                status TEXT NOT NULL,
                sprawdzone INTEGER NOT NULL DEFAULT 0,
                wykrycia INTEGER NOT NULL DEFAULT 0,
                blad TEXT NULL
            )",
        );
        $this->db->query(
            "CREATE TABLE {$p('mcs_ustawienia')} (
                klucz TEXT PRIMARY KEY,
                wartosc TEXT NULL,
                updated_at TEXT NULL
            )",
        );
    }

    protected function tearDown(): void
    {
        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        OpcjeMcs::ustawModel(null);
        parent::tearDown();
    }

    /**
     * @param list<string> $ips
     */
    private function serwis(array $ips, callable $transport, callable $zegar, int $budzetS): Serwis
    {
        $skaner = new SkanerUslug($transport, static fn (string $ip, int $port, float $t): ?string => null, 0.2);

        return new Serwis(
            $this->db,
            $skaner,
            new IncydentZapis($this->db),
            new AsMatcher(),
            $zegar,
            static fn (): array => $ips,
            $budzetS,
        );
    }

    /** @return list<string> */
    private function stoIp(): array
    {
        $ips = [];
        for ($i = 1; $i <= 100; $i++) {
            $ips[] = '10.0.0.' . $i;
        }

        return $ips;
    }

    public function testStoIpWKilkuPrzebiegachKazdeRazIKursor(): void
    {
        $skanowania = []; // ip => liczba wywołań transportu
        $transport = static function (string $proto, string $ip, int $port, string $payload, float $t) use (&$skanowania): ?string {
            $skanowania[$ip] = ($skanowania[$ip] ?? 0) + 1;

            return null;
        };
        $t     = 1_000_000;
        $zegar = static function () use (&$t): int {
            return ++$t;
        };
        $s = $this->serwis($this->stoIp(), $transport, $zegar, 1);

        // przebieg 1: jedna grupa (32 IP), potem budżet
        $w = $s->uruchom();
        $this->assertSame('ok', $w['status']);
        $this->assertStringContainsString('w toku', $w['msg']);
        $this->assertSame('10.0.0.32', $s->stan()['kursor_ip']);
        $przebiegOd = $s->stan()['przebieg_od'];
        $this->assertNotNull($przebiegOd);
        // w trakcie przebiegu bez wpisu historii
        $this->assertSame(0, $this->db->table('mcs_siec_skan_historia')->countAllResults());

        // przebiegi 2 i 3: kursor idzie do przodu
        $s->uruchom();
        $this->assertSame('10.0.0.64', $s->stan()['kursor_ip']);
        $s->uruchom();
        $this->assertSame('10.0.0.96', $s->stan()['kursor_ip']);
        $this->assertSame(0, $this->db->table('mcs_siec_skan_historia')->countAllResults());

        // przebieg 4: ostatnia grupa — koniec pełnego przebiegu
        $w = $s->uruchom();
        $this->assertSame('ok', $w['status']);
        $this->assertStringContainsString('sprawdzone=100', $w['msg']);
        $stan = $s->stan();
        $this->assertNull($stan['kursor_ip']);
        $this->assertSame(100, (int) $stan['sprawdzone']);

        // każdy IP przeskanowany dokładnie raz: 5 usług prostych przez transport na IP
        $this->assertCount(100, $skanowania);
        foreach ($skanowania as $ip => $ile) {
            $this->assertSame(5, $ile, 'IP ' . $ip);
        }

        // historia: jeden wpis na pełny przebieg, started_at = przebieg_od
        $hist = $this->db->table('mcs_siec_skan_historia')->get()->getResultArray();
        $this->assertCount(1, $hist);
        $this->assertSame('ok', $hist[0]['status']);
        $this->assertSame(100, (int) $hist[0]['sprawdzone']);
        $this->assertSame($przebiegOd, $hist[0]['started_at']);

        // kolejne uruchomienie po zakończeniu = pominieto (harmonogram)
        $w = $s->uruchom();
        $this->assertSame('pominieto', $w['status']);
        $this->assertStringContainsString('harmonogram', $w['msg']);
    }

    public function testZamykanieWykrycTylkoDlaIpZPorcji(): void
    {
        $wykrywaj  = true;
        $transport = static function (string $proto, string $ip, int $port, string $payload, float $t) use (&$wykrywaj): ?string {
            if ($wykrywaj && $port === 6379 && in_array($ip, ['10.0.0.5', '10.0.0.50'], true)) {
                return "+PONG\r\n";
            }

            return null;
        };
        $t     = 1_000_000;
        $zegar = static function () use (&$t): int {
            return ++$t;
        };
        $s = $this->serwis($this->stoIp(), $transport, $zegar, 1);

        // pełny przebieg #1: wykrycia redis na .5 (grupa 1) i .50 (grupa 2)
        for ($i = 0; $i < 4; $i++) {
            $s->uruchom();
        }
        $this->assertNull($s->stan()['kursor_ip']);
        $this->assertSame(2, (int) $s->stan()['wykrycia']);
        $this->assertSame(2, $this->db->table('mcs_siec_skan_wyniki')->where('otwarta', true)->countAllResults());

        // przebieg #2: usługi zniknęły
        $wykrywaj = false;
        $t       += 50000; // po harmonogramie i interwale

        // wywołanie 1: grupa [1..32] — .5 w porcji → zamknięte; .50 poza porcjią → zostaje otwarte
        $w = $s->uruchom();
        $this->assertSame('ok', $w['status']);
        $this->assertStringContainsString('w toku', $w['msg']);
        $row5 = $this->db->table('mcs_siec_skan_wyniki')->where('ip', '10.0.0.5')->where('usluga', 'redis_noauth')->get()->getRowArray();
        $this->assertSame(0, (int) $row5['otwarta'], 'wykrycie, które zniknęło, ma być zamknięte gdy jego IP jest skanowane');
        $row50 = $this->db->table('mcs_siec_skan_wyniki')->where('ip', '10.0.0.50')->where('usluga', 'redis_noauth')->get()->getRowArray();
        $this->assertSame(1, (int) $row50['otwarta'], 'wykrycie z IP spoza porcji nie jest zamykane w trakcie');

        // wywołanie 2: grupa [33..64] — .50 w porcji → zamknięte
        $s->uruchom();
        $row50 = $this->db->table('mcs_siec_skan_wyniki')->where('ip', '10.0.0.50')->where('usluga', 'redis_noauth')->get()->getRowArray();
        $this->assertSame(0, (int) $row50['otwarta']);

        // dokończenie przebiegu #2
        $s->uruchom();
        $s->uruchom();
        $this->assertNull($s->stan()['kursor_ip']);
        $this->assertSame(0, $this->db->table('mcs_siec_skan_wyniki')->where('otwarta', true)->countAllResults());
    }

    public function testWyjatekWPorcjiZostawiaKursorIUstawiaBackoff(): void
    {
        $rzuc      = false;
        $transport = static function (string $proto, string $ip, int $port, string $payload, float $t) use (&$rzuc): ?string {
            if ($rzuc) {
                throw new \RuntimeException('awaria transportu');
            }

            return null;
        };
        $t     = 1_000_000;
        $zegar = static function () use (&$t): int {
            return ++$t;
        };
        $s = $this->serwis($this->stoIp(), $transport, $zegar, 1);

        // przebieg 1: grupa 1 bez błędu
        $w = $s->uruchom();
        $this->assertSame('ok', $w['status']);
        $this->assertSame('10.0.0.32', $s->stan()['kursor_ip']);

        // wyjątek w kolejnej porcji
        $rzuc = true;
        $w    = $s->uruchom();
        $this->assertSame('blad', $w['status']);
        $stan = $s->stan();
        $this->assertSame('10.0.0.32', $stan['kursor_ip'], 'kursor zostaje — po backoffie skan idzie dalej od tego miejsca');
        $this->assertSame(1, (int) $stan['bledy_z_rzedu']);
        $this->assertNotNull($stan['nastepne_po']);

        // od razu po błędzie: pominięcie z powodu backoffu
        $w = $s->uruchom();
        $this->assertSame('pominieto', $w['status']);
        $this->assertStringContainsString('backoff', $w['msg']);

        // po backoffie skan kontynuuje od kursora
        $t    += 50000;
        $rzuc = false;
        $w    = $s->uruchom();
        $this->assertSame('ok', $w['status']);
        $this->assertStringContainsString('w toku', $w['msg']);
        $this->assertSame('10.0.0.64', $s->stan()['kursor_ip']);
    }

    public function testKursorZaOstatnimIpKonczyPrzebiegNormalnie(): void
    {
        $this->db->table('mcs_siec_skan_stan')->where('id', 1)->update([
            'kursor_ip'   => '10.0.0.200',
            'przebieg_od' => Serwis::fmt(999900),
        ]);

        $transport = static fn (string $proto, string $ip, int $port, string $payload, float $t): ?string => null;
        $t         = 1_000_000;
        $zegar     = static function () use (&$t): int {
            return ++$t;
        };
        $s = $this->serwis(['10.0.0.1', '10.0.0.2'], $transport, $zegar, 60);

        $w = $s->uruchom();
        $this->assertSame('ok', $w['status']);
        $this->assertNull($s->stan()['kursor_ip']);

        $hist = $this->db->table('mcs_siec_skan_historia')->get()->getResultArray();
        $this->assertCount(1, $hist);
        $this->assertSame(Serwis::fmt(999900), $hist[0]['started_at']);
    }
}
