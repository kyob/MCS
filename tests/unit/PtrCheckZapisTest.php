<?php

use App\Libraries\IncydentZapis;
use App\Libraries\OpcjeMcs;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\Siec\PtrResolver;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use McsPluginy\ptr_check\BladDns;
use McsPluginy\ptr_check\Serwis;

/**
 * ptr_check na SQLite: rozróżnienie „brak PTR” od błędu resolvera DNS (BladDns)
 * oraz nawrót problemu — incydent ukryty po naprawie ma się odkryć, gdy problem
 * wraca (ale nie gdy użytkownik ukrył go ręcznie przy trwającym problemie).
 *
 * @internal
 */
final class PtrCheckZapisTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate   = false;
    protected $refresh   = false;
    protected $namespace = '';

    private const TABELE = ['mcs_obserwacje', 'mcs_incydenty', 'mcs_ptr_historia', 'mcs_ptr_ip', 'mcs_ptr_stan', 'mcs_ustawienia'];

    protected function setUp(): void
    {
        parent::setUp();

        // Izolacja od stanu statycznego OpcjeMcs zostawionego przez inne testy
        // (jak w bootstrapie testów: bez DB — same .env / domyślne).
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
            "CREATE TABLE {$p('mcs_ptr_ip')} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ip TEXT NOT NULL UNIQUE,
                ptr TEXT NULL,
                forward_ip TEXT NULL,
                status TEXT NOT NULL DEFAULT 'blad',
                problem_opis TEXT NOT NULL DEFAULT '',
                incydent_id INTEGER NULL,
                sprawdzone_at TEXT NOT NULL
            )",
        );
        $this->db->query(
            "CREATE TABLE {$p('mcs_ptr_stan')} (
                id INTEGER PRIMARY KEY,
                ostatnia_proba_at TEXT NULL,
                ostatnie_ok_at TEXT NULL,
                nastepne_po TEXT NULL,
                bledy_z_rzedu INTEGER NOT NULL DEFAULT 0,
                ostatni_blad TEXT NULL,
                ostatni_blad_at TEXT NULL,
                wynik TEXT NOT NULL DEFAULT 'brak',
                wynik_at TEXT NULL,
                problemy INTEGER NOT NULL DEFAULT 0,
                sprawdzone INTEGER NOT NULL DEFAULT 0
            )",
        );
        $this->db->table('mcs_ptr_stan')->insert(['id' => 1]);
        $this->db->query(
            "CREATE TABLE {$p('mcs_ptr_historia')} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                started_at TEXT NOT NULL,
                zakonczono TEXT NULL,
                status TEXT NOT NULL,
                sprawdzone INTEGER NOT NULL DEFAULT 0,
                problemy INTEGER NOT NULL DEFAULT 0,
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

    /** @var list<resource> */
    private array $atrapy = [];

    protected function tearDown(): void
    {
        foreach ($this->atrapy as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        $this->atrapy = [];
        foreach (self::TABELE as $t) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($t));
        }
        OpcjeMcs::ustawModel(null);
        parent::tearDown();
    }

    /**
     * @param list<string>             $ips
     * @param callable(string): string $ptrLookup     zwraca PTR albo '' ; może rzucić BladDns
     * @param callable(string): string $forwardLookup zwraca IP albo ''
     */
    private function serwis(array $ips, callable $ptrLookup, callable $forwardLookup): Serwis
    {
        return new Serwis(
            $this->db,
            new IncydentZapis($this->db),
            new AsMatcher(),
            null,
            static fn (): int => time(),
            static fn (): array => $ips,
            $ptrLookup,
            $forwardLookup,
        );
    }

    public function testNawrotProblemuPoNaprawieOdkrywaIncydent(): void
    {
        $ip      = '198.51.100.10';
        $ptr     = ''; // na start awaria: brak PTR
        $forward = '';
        $s       = $this->serwis(
            [$ip],
            static function (string $adres) use (&$ptr): string {
                return $ptr;
            },
            static function (string $nazwa) use (&$forward): string {
                return $forward;
            },
        );

        // 1) awaria: brak PTR → nowy incydent, widoczny
        $w = $s->odswiezJeden($ip);
        $this->assertSame('brak_ptr', $w['status']);
        $inc = $this->db->table('mcs_incydenty')->where('podmiot', $ip)->get()->getRowArray();
        $this->assertNotNull($inc);
        $this->assertSame(0, (int) $inc['ukryty_w_ui']);
        $incydentId = (int) $inc['id'];

        // 2) naprawa: PTR + forward zgodny → status ok, incydent zostaje ukryty
        $ptr     = 'host-10.example.pl';
        $forward = $ip;
        $w       = $s->odswiezJeden($ip);
        $this->assertSame('ok', $w['status']);
        $inc = $this->db->table('mcs_incydenty')->where('id', $incydentId)->get()->getRowArray();
        $this->assertSame(1, (int) $inc['ukryty_w_ui']);

        // 3) nawrót awarii: ten sam klucz dedup — incydent ma się odkryć
        $ptr     = '';
        $forward = '';
        $w       = $s->odswiezJeden($ip);
        $this->assertSame('brak_ptr', $w['status']);
        $inc = $this->db->table('mcs_incydenty')->where('id', $incydentId)->get()->getRowArray();
        $this->assertSame(0, (int) $inc['ukryty_w_ui'], 'nawrót problemu po naprawie ma odkryć incydent');
        $this->assertSame(1, $this->db->table('mcs_incydenty')->countAllResults());
    }

    public function testNawrotPrzezInnyProblemOdkrywaIncydent(): void
    {
        $ip      = '198.51.100.12';
        $ptr     = '';
        $forward = '';
        $s       = $this->serwis(
            [$ip],
            static function (string $adres) use (&$ptr): string {
                return $ptr;
            },
            static function (string $nazwa) use (&$forward): string {
                return $forward;
            },
        );

        // brak_ptr → ok (ukryty) → mismatch → brak_ptr: ostatni incydent ma być widoczny
        $kroki = [
            ['', '', 'brak_ptr'],
            ['host-12.example.pl', $ip, 'ok'],
            ['host-12.example.pl', '198.51.100.99', 'mismatch'],
            ['', '', 'brak_ptr'],
        ];
        foreach ($kroki as [$ptr, $forward, $status]) {
            $this->assertSame($status, $s->odswiezJeden($ip)['status']);
        }

        $inc = $this->db->table('mcs_incydenty')->where('klucz_dedupu', 'ptr_check|' . $ip . '|brak_ptr')->get()->getRowArray();
        $this->assertSame(0, (int) $inc['ukryty_w_ui']);
    }

    public function testRecznieUkrytyIncydentPrzyTrwajacymProblemieZostajeUkryty(): void
    {
        $ip = '198.51.100.11';
        $s  = $this->serwis(
            [$ip],
            static fn (string $adres): string => '',
            static fn (string $nazwa): string => '',
        );

        $w = $s->odswiezJeden($ip);
        $this->assertSame('brak_ptr', $w['status']);
        $inc = $this->db->table('mcs_incydenty')->where('podmiot', $ip)->get()->getRowArray();
        $this->assertNotNull($inc);
        $incydentId = (int) $inc['id'];

        // Użytkownik ukrywa incydent ręcznie przyciskiem „Ukryj”, problem trwa nadal.
        $this->db->table('mcs_incydenty')->where('id', $incydentId)->update(['ukryty_w_ui' => true]);

        // Kolejne sprawdzenie: nadal brak PTR (poprzedni status też był problemem).
        $w = $s->odswiezJeden($ip);
        $this->assertSame('brak_ptr', $w['status']);

        $inc = $this->db->table('mcs_incydenty')->where('id', $incydentId)->get()->getRowArray();
        $this->assertSame(1, (int) $inc['ukryty_w_ui'], 'ręczne ukrycie przy trwającym problemie nie może być cofnięte');
        $this->assertSame(1, $this->db->table('mcs_incydenty')->countAllResults());
    }

    public function testPojedynczyBladDnsNieZmieniaStanuIp(): void
    {
        $ipOk      = '198.51.100.20';
        $ipBlad    = '198.51.100.21';
        $ipProblem = '198.51.100.22';

        // Poprzedni stan IP, dla którego resolver nie odpowie: status ok ze starym PTR.
        $this->db->table('mcs_ptr_ip')->insert([
            'ip'            => $ipBlad,
            'ptr'           => 'stary.example.pl',
            'forward_ip'    => $ipBlad,
            'status'        => 'ok',
            'problem_opis'  => '',
            'incydent_id'   => null,
            'sprawdzone_at' => '2026-01-01 00:00:00+00',
        ]);

        $s = $this->serwis(
            [$ipOk, $ipBlad, $ipProblem],
            static function (string $ip) use ($ipOk, $ipBlad): string {
                if ($ip === $ipBlad) {
                    throw new BladDns('ptr_check: resolver DNS nie odpowiedział dla ' . $ip);
                }

                return $ip === $ipOk ? 'host-20.example.pl' : '';
            },
            static fn (string $ptr): string => $ptr === 'host-20.example.pl' ? '198.51.100.20' : '',
        );

        $wynik = $s->uruchom();

        $this->assertSame('ok', $wynik['status']);
        $this->assertStringContainsString('błędy DNS=1', $wynik['msg']);

        // IP z błędem DNS: wiersz nietknięty, bez incydentu.
        $row = $this->db->table('mcs_ptr_ip')->where('ip', $ipBlad)->get()->getRowArray();
        $this->assertSame('ok', $row['status']);
        $this->assertSame('stary.example.pl', $row['ptr']);
        $this->assertSame('2026-01-01 00:00:00+00', $row['sprawdzone_at']);
        $this->assertSame(0, $this->db->table('mcs_incydenty')->where('podmiot', $ipBlad)->countAllResults());

        // Pozostałe IP zapisane normalnie.
        $this->assertSame('ok', $this->db->table('mcs_ptr_ip')->where('ip', $ipOk)->get()->getRowArray()['status']);
        $this->assertSame('brak_ptr', $this->db->table('mcs_ptr_ip')->where('ip', $ipProblem)->get()->getRowArray()['status']);
        $this->assertSame(1, $this->db->table('mcs_incydenty')->where('podmiot', $ipProblem)->countAllResults());
    }

    public function testWiekszoscBledowDnsDajeStatusBladIBackoff(): void
    {
        $ipBlad1 = '198.51.100.30';
        $ipBlad2 = '198.51.100.31';
        $ipOk    = '198.51.100.32';

        $s = $this->serwis(
            [$ipBlad1, $ipBlad2, $ipOk],
            static function (string $ip) use ($ipOk): string {
                if ($ip === $ipOk) {
                    return 'host-32.example.pl';
                }
                throw new BladDns('ptr_check: resolver DNS nie odpowiedział dla ' . $ip);
            },
            static fn (string $ptr): string => $ptr === 'host-32.example.pl' ? '198.51.100.32' : '',
        );

        $wynik = $s->uruchom();

        $this->assertSame('blad', $wynik['status']);
        $this->assertStringContainsString('ptr_check: resolver DNS nie odpowiada (błędy 2 z 3)', $wynik['msg']);
        // Poprawny wynik został zapisany przed błędem — bez dopisku „wynik bez zmian”.
        $this->assertStringNotContainsString('wynik bez zmian', $wynik['msg']);

        // Backoff zapisany w stanie.
        $stan = $s->stan();
        $this->assertSame(1, (int) $stan['bledy_z_rzedu']);
        $this->assertNotNull($stan['nastepne_po']);

        // Poprawne IP zapisane; IP z błędem DNS bez wiersza i bez incydentu.
        $this->assertSame('ok', $this->db->table('mcs_ptr_ip')->where('ip', $ipOk)->get()->getRowArray()['status']);
        $this->assertNull($this->db->table('mcs_ptr_ip')->where('ip', $ipBlad1)->get()->getRowArray());
        $this->assertNull($this->db->table('mcs_ptr_ip')->where('ip', $ipBlad2)->get()->getRowArray());
        $this->assertSame(0, $this->db->table('mcs_incydenty')->countAllResults());

        // Historia przebiegu ze statusem blad.
        $hist = $this->db->table('mcs_ptr_historia')->orderBy('id', 'DESC')->get()->getRowArray();
        $this->assertSame('blad', $hist['status']);
    }

    public function testOdswiezJedenPrzyBledzieDnsRzucaINieZapisuje(): void
    {
        $ip = '198.51.100.40';
        $this->db->table('mcs_ptr_ip')->insert([
            'ip'            => $ip,
            'ptr'           => 'stary.example.pl',
            'forward_ip'    => $ip,
            'status'        => 'ok',
            'problem_opis'  => '',
            'incydent_id'   => null,
            'sprawdzone_at' => '2026-01-01 00:00:00+00',
        ]);

        $s = $this->serwis(
            [$ip],
            static function (string $adres): string {
                throw new BladDns('ptr_check: resolver DNS nie odpowiedział dla ' . $adres);
            },
            static fn (string $nazwa): string => '',
        );

        try {
            $s->odswiezJeden($ip);
            $this->fail('Oczekiwano BladDns z odswiezJeden().');
        } catch (BladDns $e) {
            $this->assertStringContainsString($ip, $e->getMessage());
        }

        $row = $this->db->table('mcs_ptr_ip')->where('ip', $ip)->get()->getRowArray();
        $this->assertSame('ok', $row['status']);
        $this->assertSame('2026-01-01 00:00:00+00', $row['sprawdzone_at']);
        $this->assertSame(0, $this->db->table('mcs_incydenty')->countAllResults());
    }

    private function resolver(string $tryb = ''): PtrResolver
    {
        $p = proc_open([PHP_BINARY, TESTPATH . '_support/fake_dns.php', $tryb], [1 => ['pipe', 'w']], $rury);
        $this->assertIsResource($p);
        $this->atrapy[] = $p;
        $port = (int) fgets($rury[1]);
        $this->assertGreaterThan(0, $port);

        return new PtrResolver('127.0.0.1', $port, 200);
    }

    /** @param list<string> $ips Serwis z prawdziwym (równoległym) odpytywaniem atrapy DNS. */
    private function serwisDns(array $ips, PtrResolver $resolver): Serwis
    {
        return new Serwis($this->db, new IncydentZapis($this->db), new AsMatcher(), $resolver, static fn (): int => time(), static fn (): array => $ips);
    }

    /** @return array<string, array<string, mixed>> */
    private function wierszePtr(): array
    {
        return array_column($this->db->table('mcs_ptr_ip')->get()->getResultArray(), null, 'ip');
    }

    /** Widoczny incydent sprzed przebiegu — nie może zniknąć, gdy resolver milczy. */
    private function stary(string $ip): void
    {
        (new Serwis($this->db, new IncydentZapis($this->db), new AsMatcher(), null, static fn (): int => time(), null, static fn (): string => '', static fn (): string => ''))->odswiezJeden($ip);
    }

    public function testRownolegleZachowujeOcene(): void
    {
        $ips = array_map(static fn (int $d): string => '198.51.100.' . $d, range(1, 10));
        $w   = $this->serwisDns($ips, $this->resolver())->uruchom();

        $this->assertSame('ok', $w['status']);
        $this->assertStringContainsString('błędy DNS=2', $w['msg']); // SERVFAIL i timeout PTR
        $statusy = array_map(static fn (array $r): string => $r['status'], $this->wierszePtr());
        ksort($statusy, SORT_NATURAL);
        $this->assertSame([
            '198.51.100.1'  => 'ok',
            '198.51.100.2'  => 'brak_ptr',    // NXDOMAIN
            '198.51.100.4'  => 'ok',          // dwa rekordy PTR
            '198.51.100.5'  => 'ok',          // CNAME (RFC 2317)
            '198.51.100.7'  => 'mismatch',
            '198.51.100.8'  => 'bez_forward', // SERVFAIL na forward
            '198.51.100.9'  => 'bez_forward', // timeout forward, resolver żyje
            '198.51.100.10' => 'bez_forward', // NXDOMAIN na forward
        ], $statusy);
    }

    public function testOdswiezIpv6(): void
    {
        $w = $this->serwisDns([], $this->resolver())->odswiezJeden('2001:db8::1');

        $this->assertSame('v6.test.invalid', $w['ptr']);
        $this->assertSame('bez_forward', $w['status']);
    }

    public function testMartwyResolverPrzerywaPrzebiegBezZapisu(): void
    {
        $this->stary('198.51.1.1');
        $ips = [];
        for ($i = 0; $i < 2000; $i++) {
            $ips[] = '198.51.' . (1 + intdiv($i, 250)) . '.' . (1 + $i % 250);
        }
        $start = microtime(true);
        $w     = $this->serwisDns($ips, $this->resolver('martwy'))->uruchom();

        $this->assertLessThan(8.0, microtime(true) - $start); // bez bezpiecznika ok. 13 s
        $this->assertSame('blad', $w['status']);
        $this->assertStringContainsString('przebieg przerwany', $w['msg']);
        $this->assertSame(['198.51.1.1'], array_keys($this->wierszePtr()));
        $this->assertSame(1, $this->db->table('mcs_incydenty')->where('ukryty_w_ui', false)->countAllResults());
    }

    public function testMilczacaStrefaNiePrzerywaPrzebiegu(): void
    {
        $ips = [];
        for ($i = 1; $i <= 120; $i++) {
            $ips[] = '198.51.9.' . $i;
        }
        for ($i = 11; $i <= 160; $i++) {
            $ips[] = '198.51.1.' . $i;
        }
        $w = $this->serwisDns($ips, $this->resolver())->uruchom();

        $this->assertSame('ok', $w['status']);
        $this->assertSame(150, $w['sprawdzone']);
        $this->assertStringContainsString('błędy DNS=120', $w['msg']);
    }

    public function testMilczacyForwardNieZamykaIncydentow(): void
    {
        $this->stary('198.51.1.1');
        $ips = ['198.51.100.2']; // NXDOMAIN — ta odpowiedź jest wiarygodna i zostaje zapisana
        for ($i = 1; $i <= 120; $i++) {
            $ips[] = '198.51.1.' . $i;
        }
        $w = $this->serwisDns($ips, $this->resolver('bez-forward'))->uruchom();

        $this->assertSame('blad', $w['status']);
        $this->assertStringContainsString('przebieg przerwany', $w['msg']);
        $wiersze = $this->wierszePtr();
        $this->assertSame(['198.51.1.1', '198.51.100.2'], array_keys($wiersze));
        $this->assertSame('brak_ptr', $wiersze['198.51.1.1']['status']);
        $this->assertSame(2, $this->db->table('mcs_incydenty')->where('ukryty_w_ui', false)->countAllResults());
    }
}
