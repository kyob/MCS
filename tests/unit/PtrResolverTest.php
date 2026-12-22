<?php

use App\Libraries\Dnsbl\DnsPakiet;
use App\Libraries\Siec\PtrResolver;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * PtrResolver (issue #447): zamiennik blokującego gethostbyaddr — UDP + twardy timeout.
 *
 * @internal
 */
final class PtrResolverTest extends CIUnitTestCase
{
    /** @var list<array{0: resource, 1: array<int, resource>}> procesy fake DNS do sprzątnięcia */
    private array $procesyDns = [];

    protected function tearDown(): void
    {
        foreach ($this->procesyDns as [$proc, $rury]) {
            foreach ($rury as $rura) {
                if (is_resource($rura)) {
                    fclose($rura);
                }
            }
            if (is_resource($proc)) {
                proc_terminate($proc);
                proc_close($proc);
            }
        }
        $this->procesyDns = [];

        parent::tearDown();
    }

    public function testNazwaPtrIpv4(): void
    {
        $this->assertSame('10.100.51.198.in-addr.arpa', PtrResolver::nazwaPtr('198.51.100.10'));
    }

    public function testNazwaPtrIpv6(): void
    {
        $this->assertSame(
            '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
            PtrResolver::nazwaPtr('2001:db8::1'),
        );
    }

    public function testNieprawidlowyIpZwracaNullBezSieci(): void
    {
        $r = new PtrResolver('127.0.0.1', 53, 100);

        $this->assertNull($r->lookup('nie-ip'));
        $this->assertNull($r->lookup(''));
    }

    /**
     * DoD issue #447: przy braku odpowiedzi DNS request nie trwa dłużej niż timeout.
     * (W środowisku bez resolvert na 127.0.0.1:53 lookup kończy się od razu przez odmowę;
     * przy „cichym” resolverze pilnuje tego pętla stream_select do terminu.)
     */
    public function testLookupNiePrzekraczaTwardegoTimeoutu(): void
    {
        $timeoutMs = 120;
        $r         = new PtrResolver('127.0.0.1', 53, $timeoutMs);

        $start = microtime(true);
        $wynik = $r->lookup('203.0.113.7'); // TEST-NET-3 — bez PTR
        $czas  = microtime(true) - $start;

        $this->assertNull($wynik);
        $this->assertLessThan(2.0, $czas, 'lookup PTR musi być ograniczony twardym timeoutem');
    }

    public function testParsujPtrZwracaNazweZRekorduPtr(): void
    {
        $id    = 0x1234;
        $query = DnsPakiet::zapytanie($id, '10.100.51.198.in-addr.arpa', PtrResolver::TYP_PTR);
        $rdata = $this->kodujNazwe('host.example.test');

        // odpowiedź: QR=1, RD/RA, qd=1, an=1; owner = wskaźnik kompresji do pytania (0xC00C)
        $odp = pack('nnnnnn', $id, 0x8180, 1, 1, 0, 0)
            . substr($query, 12)
            . "\xC0\x0C" . pack('nnNn', PtrResolver::TYP_PTR, 1, 300, strlen($rdata)) . $rdata;

        $this->assertSame('host.example.test', PtrResolver::parsujPtr($odp, $id));
    }

    public function testParsujPtrCzytaWskaznikKompresjiWRdata(): void
    {
        $id    = 0x00FF;
        $query = DnsPakiet::zapytanie($id, '7.113.0.203.in-addr.arpa', PtrResolver::TYP_PTR);

        // rdata = wskaźnik do nazwy pytania (0xC00C) — PTR wskazuje na in-addr.arpa
        $odp = pack('nnnnnn', $id, 0x8180, 1, 1, 0, 0)
            . substr($query, 12)
            . "\xC0\x0C" . pack('nnNn', PtrResolver::TYP_PTR, 1, 300, 2) . "\xC0\x0C";

        $this->assertSame('7.113.0.203.in-addr.arpa', PtrResolver::parsujPtr($odp, $id));
    }

    public function testParsujPtrNxdomainIbrakRekorduZwracaNull(): void
    {
        $id    = 0x0007;
        $query = DnsPakiet::zapytanie($id, '10.100.51.198.in-addr.arpa', PtrResolver::TYP_PTR);

        $nx = pack('nnnnnn', $id, 0x8183, 1, 0, 0, 0) . substr($query, 12); // NXDOMAIN
        $this->assertNull(PtrResolver::parsujPtr($nx, $id));

        $ok = pack('nnnnnn', $id, 0x8180, 1, 0, 0, 0) . substr($query, 12); // NOERROR, brak odpowiedzi
        $this->assertNull(PtrResolver::parsujPtr($ok, $id));
    }

    public function testParsujPtrOdrzucaObcyPakiet(): void
    {
        $id    = 0x1234;
        $query = DnsPakiet::zapytanie($id, '10.100.51.198.in-addr.arpa', PtrResolver::TYP_PTR);
        $rdata = $this->kodujNazwe('host.example.test');
        $odp   = pack('nnnnnn', $id, 0x8180, 1, 1, 0, 0)
            . substr($query, 12)
            . "\xC0\x0C" . pack('nnNn', PtrResolver::TYP_PTR, 1, 300, strlen($rdata)) . $rdata;

        // zły ID
        $this->assertNull(PtrResolver::parsujPtr($odp, 0x9999));
        // brak bitu QR (to zapytanie, nie odpowiedź)
        $zle = pack('nnnnnn', $id, 0x0100, 1, 1, 0, 0) . substr($odp, 12);
        $this->assertNull(PtrResolver::parsujPtr($zle, $id));
        // za krótki bufor
        $this->assertNull(PtrResolver::parsujPtr('abc', $id));
    }

    public function testZapytajNieprawidlowyIpJestBledem(): void
    {
        $r = new PtrResolver('127.0.0.1', 53, 100);

        $this->assertSame(['stan' => 'blad', 'nazwa' => null], $r->zapytaj('nie-ip'));
        $this->assertSame(['stan' => 'blad', 'nazwa' => null], $r->zapytaj(''));
    }

    public function testZapytajZamknietyPortJestBledem(): void
    {
        // Port UDP bez słuchacza: odmowa ICMP albo timeout — w obu przypadkach „blad”, nie „brak”.
        $port = $this->wolnyPortUdp();
        $r    = new PtrResolver('127.0.0.1', $port, 200);

        $this->assertSame('blad', $r->zapytaj('198.51.100.10')['stan']);
        $this->assertNull($r->lookup('198.51.100.10'));
    }

    public function testZapytajTimeoutJestBledem(): void
    {
        // Gniazdo UDP otwarte, ale nikt nie odpowiada — czekamy do twardego timeoutu.
        $gniazdo = stream_socket_server('udp://127.0.0.1:0', $err, $msg, STREAM_SERVER_BIND);
        $this->assertNotFalse($gniazdo, 'bind UDP: ' . $msg);
        $port = (int) substr(strrchr((string) stream_socket_get_name($gniazdo, false), ':'), 1);
        $r    = new PtrResolver('127.0.0.1', $port, 150);

        $start = microtime(true);
        $wynik = $r->zapytaj('198.51.100.10');
        $czas  = microtime(true) - $start;
        fclose($gniazdo);

        $this->assertSame(['stan' => 'blad', 'nazwa' => null], $wynik);
        $this->assertLessThan(2.0, $czas, 'zapytaj musi być ograniczone twardym timeoutem');
    }

    public function testZapytajOkGdyOdpowiedzZRekordemPtr(): void
    {
        $port = $this->startFakeDns('ptr');
        $r    = new PtrResolver('127.0.0.1', $port, 1000);

        $wynik = $r->zapytaj('198.51.100.10');

        $this->assertSame('ok', $wynik['stan']);
        $this->assertSame('host.example.test', $wynik['nazwa']);
        $this->assertSame('host.example.test', $r->lookup('198.51.100.10'));
    }

    public function testZapytajBrakGdyNxdomain(): void
    {
        $port = $this->startFakeDns('nxdomain');
        $r    = new PtrResolver('127.0.0.1', $port, 1000);

        $this->assertSame(['stan' => 'brak', 'nazwa' => null], $r->zapytaj('198.51.100.10'));
        $this->assertNull($r->lookup('198.51.100.10'));
    }

    public function testZapytajBrakGdyNoErrorBezRekorduPtr(): void
    {
        $port = $this->startFakeDns('noerror');
        $r    = new PtrResolver('127.0.0.1', $port, 1000);

        $this->assertSame(['stan' => 'brak', 'nazwa' => null], $r->zapytaj('198.51.100.10'));
        $this->assertNull($r->lookup('198.51.100.10'));
    }

    public function testZapytajServfailJestBledem(): void
    {
        $port = $this->startFakeDns('servfail');
        $r    = new PtrResolver('127.0.0.1', $port, 1000);

        $this->assertSame(['stan' => 'blad', 'nazwa' => null], $r->zapytaj('198.51.100.10'));
        $this->assertNull($r->lookup('198.51.100.10'));
    }

    public function testZapytajRefusedJestBledem(): void
    {
        $port = $this->startFakeDns('refused');
        $r    = new PtrResolver('127.0.0.1', $port, 1000);

        $this->assertSame('blad', $r->zapytaj('198.51.100.10')['stan']);
    }

    public function testZapytajPakietZOdbiegajacymIdJestBledem(): void
    {
        $port = $this->startFakeDns('zlyid');
        $r    = new PtrResolver('127.0.0.1', $port, 1000);

        $this->assertSame('blad', $r->zapytaj('198.51.100.10')['stan']);
    }

    private function kodujNazwe(string $nazwa): string
    {
        $q = '';
        foreach (explode('.', rtrim($nazwa, '.')) as $etykieta) {
            $q .= chr(strlen($etykieta)) . $etykieta;
        }

        return $q . "\0";
    }

    /**
     * Wolny port UDP na loopback (gniazdo otwarte i od razu zamknięte).
     */
    private function wolnyPortUdp(): int
    {
        $gniazdo = stream_socket_server('udp://127.0.0.1:0', $err, $msg, STREAM_SERVER_BIND);
        $this->assertNotFalse($gniazdo, 'bind UDP: ' . $msg);
        $port = (int) substr(strrchr((string) stream_socket_get_name($gniazdo, false), ':'), 1);
        fclose($gniazdo);

        return $port;
    }

    /**
     * Fake resolver DNS na loopback w osobnym procesie PHP (bez sieci zewnętrznej).
     * Odpowiada na każde zapytanie pakietem zależnym od trybu:
     * ptr (rekord PTR), noerror (RCODE 0 bez odpowiedzi), nxdomain, servfail, refused,
     * zlyid (odpowiedź z innym id). Zwraca port UDP; proces sprząta tearDown().
     */
    private function startFakeDns(string $tryb): int
    {
        $kod = str_replace('__TRYB__', var_export($tryb, true), <<<'PHP'
$tryb = __TRYB__;
$s = stream_socket_server('udp://127.0.0.1:0', $err, $msg, STREAM_SERVER_BIND);
if ($s === false) { fwrite(STDERR, 'bind: ' . $msg); exit(1); }
echo ((int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1)) . "\n";
fflush(STDOUT);
while (true) {
    $peer = '';
    $buf = @stream_socket_recvfrom($s, 4096, 0, $peer);
    if (! is_string($buf) || strlen($buf) < 12 || $peer === '') { continue; }
    $h = unpack('nid/nflagi/nqd/nan/nns/nar', substr($buf, 0, 12));
    $flagi = 0x8180; // QR=1, RD=1, RA=1, RCODE=0
    $an = 0;
    $odp = '';
    if ($tryb === 'ptr') {
        $an = 1;
        $rdata = '';
        foreach (explode('.', 'host.example.test') as $e) { $rdata .= chr(strlen($e)) . $e; }
        $rdata .= "\0";
        $odp = "\xC0\x0C" . pack('nnNn', 12, 1, 300, strlen($rdata)) . $rdata;
    } elseif ($tryb === 'nxdomain') {
        $flagi = 0x8183;
    } elseif ($tryb === 'servfail') {
        $flagi = 0x8182;
    } elseif ($tryb === 'refused') {
        $flagi = 0x8185;
    }
    $id = $h['id'];
    if ($tryb === 'zlyid') { $id = ($id + 1) & 0xFFFF; }
    $pak = pack('nnnnnn', $id, $flagi, $h['qd'], $an, 0, 0) . substr($buf, 12) . $odp;
    @stream_socket_sendto($s, $pak, 0, $peer);
}
PHP);

        $proc = proc_open(
            [PHP_BINARY, '-r', $kod],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $rury,
        );
        $this->assertIsResource($proc, 'proc_open fake DNS');
        $this->procesyDns[] = [$proc, $rury];

        stream_set_blocking($rury[1], false);
        stream_set_blocking($rury[2], false);
        $port   = 0;
        $bufor  = '';
        $termin = microtime(true) + 10;
        while (microtime(true) < $termin) {
            $bufor .= (string) stream_get_contents($rury[1]);
            if (preg_match('/\d+/', $bufor, $m) === 1) {
                $port = (int) $m[0];
                break;
            }
            usleep(20000);
        }
        $this->assertGreaterThan(0, $port, 'fake DNS nie wystartował: ' . stream_get_contents($rury[2]));

        return $port;
    }
}
