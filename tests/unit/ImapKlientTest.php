<?php

namespace App\Libraries\Imap {
    /**
     * Spy na funkcje ext-imap w przestrzeni nazw klienta (cień globalnych funkcji).
     * Dzięki temu testy limity imap_timeout działają także na hoście bez ext-imap.
     * Gdy spy nie jest uzbrojony, wywołania przechodzą na oryginał (jeśli istnieje).
     */
    function imap_timeout(int $typ, int $sekundy): bool
    {
        if (\ImapSpyExtImap::$uzbrojony) {
            \ImapSpyExtImap::$zdarzenia[] = 'timeout:' . $typ . ':' . $sekundy;

            return true;
        }

        return function_exists('imap_timeout') ? \imap_timeout($typ, $sekundy) : true;
    }

    function imap_open(string $mailbox, string $user = '', string $pass = '', int $flagi = 0, int $proby = 0, array $opcje = []): mixed
    {
        if (\ImapSpyExtImap::$uzbrojony) {
            \ImapSpyExtImap::$zdarzenia[] = 'open';

            return fopen('php://memory', 'r+'); // atrapa zasobu — żadnego realnego połączenia
        }

        return function_exists('imap_open') ? \imap_open($mailbox, $user, $pass, $flagi, $proby, $opcje) : false;
    }
}

namespace {
    use App\Libraries\Imap\ImapKlientFabryka;
    use App\Libraries\Imap\ImapKlientPhpExt;
    use App\Libraries\Imap\ImapKlientStub;
    use App\Libraries\Imap\ImapUstawienia;
    use CodeIgniter\Test\CIUnitTestCase;

    // Stałe ext-imap (wartości zgodne z rozszerzeniem) — na hoście bez ext-imap trzeba je zdefiniować.
    if (! defined('IMAP_OPENTIMEOUT')) {
        define('IMAP_OPENTIMEOUT', 1);
    }
    if (! defined('IMAP_READTIMEOUT')) {
        define('IMAP_READTIMEOUT', 2);
    }

    /** Rejestr zdarzeń dla spy funkcji imap_* (patrz blok namespace App\Libraries\Imap powyżej). */
    final class ImapSpyExtImap
    {
        public static bool $uzbrojony = false;

        /** @var list<string> */
        public static array $zdarzenia = [];
    }

    /**
     * @internal
     */
    final class ImapKlientTest extends CIUnitTestCase
    {
        public function testUstawieniaPusteNieSaSkonfigurowane(): void
        {
            $u = new ImapUstawienia('', 993, '', '');
            $this->assertFalse($u->jestSkonfigurowane());
        }

        public function testUstawieniaPelne(): void
        {
            $u = new ImapUstawienia('mail.example.local', 993, 'user@example.local', 'sekret');
            $this->assertTrue($u->jestSkonfigurowane());
        }

        public function testStubListujeIOznacza(): void
        {
            $stub = new ImapKlientStub([
                [
                    'uid'        => 10,
                    'message_id' => '<a@b>',
                    'subject'    => 'Raport',
                    'zalaczniki' => [
                        ['filename' => 'x.csv', 'mime' => 'text/csv', 'tresc' => "ip,type\n1.2.3.4,open\n"],
                    ],
                ],
                [
                    'uid'         => 11,
                    'subject'     => 'Stary',
                    'przeczytane' => true,
                ],
            ]);

            $this->assertSame([10], $stub->listujUid(true));
            $this->assertSame([10, 11], $stub->listujUid(false));

            $w = $stub->pobierzWiadomosc(10);
            $this->assertSame('<a@b>', $w['message_id']);
            $this->assertSame('x.csv', $w['zalaczniki'][0]['filename']);

            $stub->oznaczPrzeczytane(10);
            $this->assertSame([], $stub->listujUid(true));
        }

        public function testFabrykaBezConfiguRzucaPoPolsku(): void
        {
            // Test braku konfiguracji nadpisuje rozszerzenieDostepne() na true, żeby na hoście
            // bez ext-imap nie wyskakiwał wcześniejszy wyjątek o braku rozszerzenia.
            // Czyścimy ewentualne env z .env testowego — używamy prefiksu którego na pewno nie ma.
            $fabryka = new class () extends ImapKlientFabryka {
                public function rozszerzenieDostepne(): bool
                {
                    return true;
                }
            };
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('uzupełnij klucze');
            $fabryka->dlaZrodla('zrodlo_bez_imap_xyz');
        }

        public function testFabrykaBezRozszerzeniaRzucaPoPolsku(): void
        {
            // Osobne, deterministyczne pokrycie ścieżki braku ext-imap — działa na każdym hoście,
            // niezależnie od tego, czy rozszerzenie jest faktycznie załadowane.
            $fabryka = new class () extends ImapKlientFabryka {
                public function rozszerzenieDostepne(): bool
                {
                    return false;
                }
            };
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Brak rozszerzenia PHP imap');
            $fabryka->dlaZrodla('zrodlo_bez_imap_xyz');
        }

        public function testFabrykaRaportujeExt(): void
        {
            $fabryka = new ImapKlientFabryka();
            $this->assertSame(extension_loaded('imap'), $fabryka->rozszerzenieDostepne());
        }

        public function testUstawLimityCzasuWywolujaImapTimeout(): void
        {
            ImapSpyExtImap::$uzbrojony  = true;
            ImapSpyExtImap::$zdarzenia = [];

            try {
                $ref    = new \ReflectionClass(ImapKlientPhpExt::class);
                $klient = $ref->newInstanceWithoutConstructor(); // bez konstruktora — ten wymaga ext-imap
                $ref->getMethod('ustawLimityCzasu')->invoke($klient);
            } finally {
                ImapSpyExtImap::$uzbrojony = false;
            }

            $this->assertSame(15, ImapKlientPhpExt::IMAP_TIMEOUT_OTWARCIE);
            $this->assertSame(30, ImapKlientPhpExt::IMAP_TIMEOUT_ODCZYT);
            $this->assertSame(
                [
                    'timeout:' . IMAP_OPENTIMEOUT . ':15',
                    'timeout:' . IMAP_READTIMEOUT . ':30',
                ],
                ImapSpyExtImap::$zdarzenia,
            );
        }

        public function testPolaczUstawiaLimityPrzedImapOpen(): void
        {
            ImapSpyExtImap::$uzbrojony  = true;
            ImapSpyExtImap::$zdarzenia = [];

            $ref    = new \ReflectionClass(ImapKlientPhpExt::class);
            $klient = $ref->newInstanceWithoutConstructor();

            // Readonly $ustawienia inicjalizujemy z zakresu klasy (konstruktor wymaga ext-imap).
            $ustawienia = new ImapUstawienia('mail.example.local', 993, 'user@example.local', 'sekret-testowy');
            $inicjalizuj = \Closure::bind(
                static function (ImapKlientPhpExt $k, ImapUstawienia $u): void {
                    $k->ustawienia = $u;
                },
                null,
                ImapKlientPhpExt::class,
            );
            $inicjalizuj($klient, $ustawienia);

            try {
                $ref->getMethod('polacz')->invoke($klient);
            } finally {
                // Atrapę „połączenia” odpinamy, żeby destruktor nie wołał imap_close.
                $ref->getProperty('polaczenie')->setValue($klient, null);
                ImapSpyExtImap::$uzbrojony = false;
            }

            $this->assertSame(
                [
                    'timeout:' . IMAP_OPENTIMEOUT . ':15',
                    'timeout:' . IMAP_READTIMEOUT . ':30',
                    'open',
                ],
                ImapSpyExtImap::$zdarzenia,
                'limity imap_timeout muszą być ustawione przed imap_open',
            );
        }

        protected function tearDown(): void
        {
            ImapSpyExtImap::$uzbrojony  = false;
            ImapSpyExtImap::$zdarzenia = [];
            parent::tearDown();
        }
    }
}
