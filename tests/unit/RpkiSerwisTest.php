<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use McsPluginy\rpki\Klient;
use McsPluginy\rpki\Serwis;

/**
 * Przebieg pluginu rpki na SQLite :memory: z podstawionym HTTP.
 *
 * @internal
 */
final class RpkiSerwisTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    private const TABELE = [
        'mcs_rpki_stan', 'mcs_rpki_prefiksy', 'mcs_rpki_historia',
        'mcs_incydenty', 'mcs_obserwacje',
    ];

    private int $teraz = 1_800_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        $p = fn (string $t): string => $this->db->prefixTable($t);
        $this->db->query("CREATE TABLE {$p('mcs_rpki_stan')} (
            id INTEGER PRIMARY KEY, ostatnia_proba_at TEXT NULL, ostatnie_ok_at TEXT NULL,
            nastepne_po TEXT NULL, bledy_z_rzedu INTEGER NOT NULL DEFAULT 0,
            ostatni_blad TEXT NULL, ostatni_blad_at TEXT NULL,
            wynik VARCHAR(16) NOT NULL DEFAULT 'brak', wynik_at TEXT NULL,
            problemy INTEGER NOT NULL DEFAULT 0, prefiksy INTEGER NOT NULL DEFAULT 0
        )");
        $this->db->table('mcs_rpki_stan')->insert([
            'id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'problemy' => 0, 'prefiksy' => 0,
        ]);
        $this->db->query("CREATE TABLE {$p('mcs_rpki_prefiksy')} (
            id INTEGER PRIMARY KEY AUTOINCREMENT, prefix VARCHAR(64) NOT NULL UNIQUE,
            rpki_status VARCHAR(16) NULL, roa_origin VARCHAR(32) NULL, roa_maxlen INTEGER NULL,
            announced INTEGER NULL, ris_peers INTEGER NULL, ris_total INTEGER NULL,
            problem INTEGER NOT NULL DEFAULT 0, problem_opis VARCHAR(255) NOT NULL DEFAULT '',
            incydent_id INTEGER NULL, sprawdzone_at TEXT NOT NULL, payload_json TEXT NULL
        )");
        $this->db->query("CREATE TABLE {$p('mcs_rpki_historia')} (
            id INTEGER PRIMARY KEY AUTOINCREMENT, started_at TEXT NOT NULL, zakonczono TEXT NULL,
            status VARCHAR(16) NOT NULL, prefiksy INTEGER NOT NULL DEFAULT 0,
            problemy INTEGER NOT NULL DEFAULT 0, blad TEXT NULL
        )");
        $this->db->query("CREATE TABLE {$p('mcs_incydenty')} (
            id INTEGER PRIMARY KEY AUTOINCREMENT, zrodlo VARCHAR(50) NOT NULL,
            klucz_dedupu VARCHAR(255) NOT NULL, podmiot_typ VARCHAR(20) NOT NULL DEFAULT 'ip',
            podmiot VARCHAR(255) NOT NULL, pierwsze_widziane TEXT NOT NULL, ostatnio_widziane TEXT NOT NULL,
            waga VARCHAR(20) NOT NULL, wersja_wagi VARCHAR(20) NULL, kategoria VARCHAR(100) NOT NULL,
            tytul VARCHAR(255) NOT NULL, port INTEGER NULL, protokol VARCHAR(20) NULL,
            ukryty_w_ui BOOLEAN NOT NULL DEFAULT 0, UNIQUE (zrodlo, klucz_dedupu)
        )");
        $this->db->query("CREATE TABLE {$p('mcs_obserwacje')} (
            id INTEGER PRIMARY KEY AUTOINCREMENT, incydent_id INTEGER NOT NULL,
            import_id INTEGER NULL, zaobserwowano_at TEXT NOT NULL, payload_json TEXT NULL, id_w_zrodle TEXT NULL
        )");
    }

    protected function tearDown(): void
    {
        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        parent::tearDown();
    }

    public function testCzesciowySukcesZapisujeUdanePrefiksyAleRaportujeBlad(): void
    {
        $http = static function (string $url): array {
            if (str_contains($url, '1.0.0.0')) {
                return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => 'Operation timed out'];
            }

            if (str_contains($url, 'rpki-validation')) {
                return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                    'status' => 'valid',
                    'validating_roas' => [['origin' => '198050', 'max_length' => 24]],
                ]]), 'blad' => ''];
            }

            return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                'first_seen' => ['prefix' => '2.0.0.0/24'],
                'visibility' => ['v4' => ['ris_peers_seeing' => 300, 'total_ris_peers' => 320]],
            ]]), 'blad' => ''];
        };

        $wynik = $this->serwis($http, ['1.0.0.0/24', '2.0.0.0/24'])->uruchom();

        $this->assertSame('blad', $wynik['status'], $wynik['msg']);
        $this->assertStringContainsString('zapisano prefiksy=1', $wynik['msg']);
        $this->assertStringContainsString('API błędy=1', $wynik['msg']);
        $this->assertStringContainsString('1.0.0.0/24', $wynik['msg']);
        $this->assertSame(1, $this->db->table('mcs_rpki_prefiksy')->countAllResults());
        $zapisany = $this->db->table('mcs_rpki_prefiksy')->get()->getRowArray();
        $this->assertSame('2.0.0.0/24', $zapisany['prefix'] ?? null);
        $stan = $this->db->table('mcs_rpki_stan')->where('id', 1)->get()->getRowArray();
        $this->assertSame(1, (int) ($stan['bledy_z_rzedu'] ?? 0));
        $this->assertSame('brak', $stan['wynik'] ?? null);
        $this->assertNull($stan['ostatnie_ok_at'] ?? null);
        $this->assertStringNotContainsString('wynik bez zmian', $wynik['msg']);
        $historia = $this->db->table('mcs_rpki_historia')->get()->getRowArray();
        $this->assertSame('blad', $historia['status'] ?? null);
        $this->assertSame(1, (int) ($historia['prefiksy'] ?? 0));
    }

    public function testMilczacaUslugaPrzerywaPetleIZachowujeWynikiWczesniejsze(): void
    {
        foreach (['rpki-validation', 'routing-status'] as $milczy) {
            $this->db->table('mcs_rpki_stan')->where('id', 1)->update(['ostatnia_proba_at' => null, 'nastepne_po' => null]);
            $wywolania = [];
            $http      = static function (string $url) use (&$wywolania, $milczy): array {
                $wywolania[] = $url;
                if (! str_contains($url, '1.0.0.0') && str_contains($url, $milczy)) {
                    return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => 'Operation timed out'];
                }

                return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                    'status'     => 'valid',
                    'visibility' => ['v4' => ['ris_peers_seeing' => 300, 'total_ris_peers' => 320]],
                ]]), 'blad' => ''];
            };

            $wynik = $this->serwis($http, ['1.0.0.0/24', '2.0.0.0/24', '3.0.0.0/24', '4.0.0.0/24'])->uruchom();

            $this->assertSame('blad', $wynik['status'], $wynik['msg']);
            $this->assertStringContainsString('zapisano prefiksy=1', $wynik['msg']);
            $this->assertSame([], array_filter($wywolania, static fn (string $u): bool => str_contains($u, '4.0.0.0')));
            $this->assertSame(['1.0.0.0/24'], array_column($this->db->table('mcs_rpki_prefiksy')->get()->getResultArray(), 'prefix'));
            $this->assertNull($this->db->table('mcs_rpki_stan')->get()->getRowArray()['ostatnie_ok_at']);
        }
    }

    public function testWszystkiePrefiksyTimeoutToBlad(): void
    {
        $http = static fn (): array => ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => 'Operation timed out'];

        $wynik = $this->serwis($http, ['1.0.0.0/24', '2.0.0.0/24'])->uruchom();

        $this->assertSame('blad', $wynik['status']);
        $this->assertStringContainsString('RIPEstat', $wynik['msg']);
        $this->assertSame(0, $this->db->table('mcs_rpki_prefiksy')->countAllResults());
        $stan = $this->db->table('mcs_rpki_stan')->where('id', 1)->get()->getRowArray();
        $this->assertSame(1, (int) ($stan['bledy_z_rzedu'] ?? 0));
    }

    public function testFirstSeenObecnyAlePeersZeroToNieogloszony(): void
    {
        // first_seen jest historyczny — przy ris_peers_seeing=0 prefiks jest NIEogłoszony
        $http = static function (string $url): array {
            if (str_contains($url, 'rpki-validation')) {
                return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                    'status' => 'valid',
                    'validating_roas' => [['origin' => '198050', 'max_length' => 24]],
                ]]), 'blad' => ''];
            }

            return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                'first_seen' => ['prefix' => '2.0.0.0/24', 'origin' => '198050'],
                'visibility' => ['v4' => ['ris_peers_seeing' => 0, 'total_ris_peers' => 320]],
            ]]), 'blad' => ''];
        };

        $wynik = $this->serwis($http, ['2.0.0.0/24'])->uruchom();

        $this->assertSame('ok', $wynik['status'], $wynik['msg']);
        $this->assertSame(1, $wynik['problemy']);
        $zapisany = $this->db->table('mcs_rpki_prefiksy')->get()->getRowArray();
        $this->assertSame(0, (int) $zapisany['announced']);
        $this->assertSame(1, (int) $zapisany['problem']);
        $this->assertStringContainsString('nieogłoszony', (string) $zapisany['problem_opis']);
        $this->assertSame(1, $this->db->table('mcs_incydenty')->countAllResults());
    }

    public function testBrakDanychWidocznosciJestBledemNieCzysto(): void
    {
        // routing-status bez visibility — błąd API zachowuje poprzedni stan zamiast raportować „czysto”
        $http = static function (string $url): array {
            if (str_contains($url, 'rpki-validation')) {
                return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                    'status' => 'valid',
                    'validating_roas' => [['origin' => '198050', 'max_length' => 24]],
                ]]), 'blad' => ''];
            }

            return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                'first_seen' => ['prefix' => '2.0.0.0/24', 'origin' => '198050'],
            ]]), 'blad' => ''];
        };

        $wynik = $this->serwis($http, ['2.0.0.0/24'])->uruchom();

        $this->assertSame('blad', $wynik['status'], $wynik['msg']);
        $this->assertStringContainsString('RIPEstat', $wynik['msg']);
        $this->assertSame(0, $this->db->table('mcs_rpki_prefiksy')->countAllResults());
        $this->assertSame(0, $this->db->table('mcs_incydenty')->countAllResults());
        $stan = $this->db->table('mcs_rpki_stan')->where('id', 1)->get()->getRowArray();
        $this->assertSame('brak', $stan['wynik'] ?? null);
        $this->assertSame(1, (int) ($stan['bledy_z_rzedu'] ?? 0));
    }

    public function testNiskaWidocznoscNieDuplikujeIncydentuPrzyZmianiePeerow(): void
    {
        $peers = 100;
        $total = 324;
        $http  = static function (string $url) use (&$peers, &$total): array {
            if (str_contains($url, 'rpki-validation')) {
                return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                    'status' => 'valid',
                    'validating_roas' => [['origin' => '198050', 'max_length' => 24]],
                ]]), 'blad' => ''];
            }

            return ['ok' => true, 'http_code' => 200, 'body' => json_encode(['data' => [
                'visibility' => ['v4' => ['ris_peers_seeing' => $peers, 'total_ris_peers' => $total]],
            ]]), 'blad' => ''];
        };

        $this->serwis($http, ['2.0.0.0/24'])->uruchom();
        $this->teraz += 3600;
        $peers = 101;
        $total = 325;
        $wynik = $this->serwis($http, ['2.0.0.0/24'])->uruchom();

        $this->assertSame('ok', $wynik['status'], $wynik['msg']);
        $this->assertSame(1, $this->db->table('mcs_incydenty')->countAllResults());
        $incydent = $this->db->table('mcs_incydenty')->get()->getRowArray();
        $this->assertSame('rpki|2.0.0.0/24|niska widoczność RIS', $incydent['klucz_dedupu'] ?? null);
        $prefiks = $this->db->table('mcs_rpki_prefiksy')->get()->getRowArray();
        $this->assertStringContainsString('101/325', (string) ($prefiks['problem_opis'] ?? ''));
    }

    /**
     * @param callable(string, int): array{ok: bool, http_code: int, body: string, blad: string} $http
     * @param list<string>                                                                        $cidry
     */
    private function serwis(callable $http, array $cidry): Serwis
    {
        return new Serwis(
            $this->db,
            new Klient('https://x/data', 5, $http),
            null,
            fn (): int => $this->teraz,
            static fn (): array => $cidry,
            static fn (): int => 198050,
        );
    }
}
