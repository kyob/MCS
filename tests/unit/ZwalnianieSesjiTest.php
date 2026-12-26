<?php

use App\Controllers\Dashboard;
use App\Controllers\Ip;
use CodeIgniter\Config\Services;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockSession;
use Config\App;
use Config\Session as SessionConfig;

/**
 * Sesja jest zamykana przed wolną pracą, a wszystkie zapisy do niej dzieją się wcześniej
 * (w testach close() frameworka nic nie robi, więc kolejność sprawdza szpieg).
 *
 * @internal
 */
final class ZwalnianieSesjiTest extends CIUnitTestCase
{
    private object $sesja;

    protected function setUp(): void
    {
        parent::setUp();

        $config      = config(SessionConfig::class);
        $this->sesja = new class (new ArrayHandler($config, '127.0.0.1'), $config) extends MockSession {
            /** @var list<string> zapisy i zamknięcia w kolejności wywołań */
            public array $dziennik = [];

            public function close()
            {
                $this->dziennik[] = 'close';
            }

            public function set($data, $value = null)
            {
                foreach (is_array($data) ? array_keys($data) : [$data] as $klucz) {
                    $this->dziennik[] = 'set ' . $klucz;
                }
                parent::set($data, $value);
            }

            public function remove($key)
            {
                foreach ((array) $key as $klucz) {
                    $this->dziennik[] = 'remove ' . $klucz;
                }
                parent::remove($key);
            }
        };
        $this->sesja->setLogger(Services::logger());
        $this->sesja->start();
        $this->sesja->dziennik = [];
        Services::injectMock('session', $this->sesja);
    }

    /**
     * @param array<string, string> $get
     */
    private function zadanie(string $metoda, string $sciezka, array $get = []): IncomingRequest
    {
        $config  = config(App::class);
        $request = new IncomingRequest($config, new SiteURI($config, $sciezka), 'php://input', new UserAgent());
        $request = $request->withMethod($metoda);
        $request->setGlobal('get', $get);
        Services::injectMock('request', $request);

        return $request;
    }

    /**
     * @return list<string> wpisy dziennika od zamknięcia sesji
     */
    private function poZamknieciu(): array
    {
        $i = array_search('close', $this->sesja->dziennik, true);
        $this->assertNotFalse($i, 'sesja nie została zamknięta');

        return array_slice($this->sesja->dziennik, (int) $i);
    }

    public function testSprawdzenieWZewnetrznymApiIdziePoZamknieciuSesji(): void
    {
        foreach (['GET', 'POST'] as $metoda) {
            $this->sesja->dziennik = [];
            $serwis                = new class ($this->sesja) {
                public bool $poZamknieciu = false;

                public function __construct(private object $sesja)
                {
                }

                public function podgladCache(string $ip): ?array
                {
                    $this->poZamknieciu = in_array('close', $this->sesja->dziennik, true);

                    return [];
                }

                public function sprawdz(string $ip, bool $force = false): array
                {
                    $this->poZamknieciu = in_array('close', $this->sesja->dziennik, true);

                    return ['ok' => true, 'z_cache' => false, 'tryb' => 'api', 'blad' => null, 'ip' => $ip, 'wynik' => []];
                }
            };
            $kontroler = new class ($serwis) extends Ip {
                public function __construct(private object $serwis)
                {
                }

                protected function nowySerwis(string $klasa): object
                {
                    return $this->serwis;
                }
            };
            $kontroler->initController($this->zadanie($metoda, 'ip/198.51.100.10/enrichment/greynoise'), Services::response(), Services::logger());
            $kontroler->greynoise('198.51.100.10');

            $this->assertTrue($serwis->poZamknieciu, $metoda);
            // JSON: nie nadpisuje adresu „poprzedniej strony” i nic nie zapisuje po zamknięciu
            $this->assertSame(['close'], $this->sesja->dziennik, $metoda);
        }
    }

    public function testFiltrySaZapisanePrzedZamknieciem(): void
    {
        $kontroler = new Dashboard();
        $kontroler->initController($this->zadanie('GET', 'dashboard/incydenty', ['okno' => '30']), Services::response(), Services::logger());

        try {
            $kontroler->incydenty();
        } catch (\Throwable) {
            // brak bazy w testach — SQL rusza dopiero po zamknięciu sesji
        }

        $this->assertSame(['close'], $this->poZamknieciu());
        $przed = array_slice($this->sesja->dziennik, 0, -1);
        $this->assertContains('set ' . \App\Libraries\DashboardFiltry::SESJA_KLUCZ, $przed);
        $this->assertContains('set _ci_previous_url', $przed);
    }

    public function testStronyZWykresamiZamykajaSesjeIPamietajaAdresStrony(): void
    {
        foreach (['speedtest', 'pomiary', 'rpki', 'ioda', 'genieacs', 'ripeAudit', 'siecSkan', 'shadowserverApi'] as $metoda) {
            $this->sesja->dziennik = [];
            $kontroler             = new Dashboard();
            $kontroler->initController($this->zadanie('GET', 'dashboard/' . $metoda), Services::response(), Services::logger());
            $kontroler->{$metoda}();

            $this->assertSame(['set _ci_previous_url', 'close'], $this->sesja->dziennik, $metoda);
        }
    }
}
