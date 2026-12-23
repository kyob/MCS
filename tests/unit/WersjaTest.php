<?php

use App\Libraries\Wersja;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class WersjaTest extends CIUnitTestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const C = 'cccccccccccccccccccccccccccccccccccccccc';

    /**
     * @param array<string, string> $pliki
     */
    private function wersja(array $pliki): string
    {
        $kat = sys_get_temp_dir() . '/mcs-wersja-' . bin2hex(random_bytes(6));
        mkdir($kat);
        foreach ($pliki as $nazwa => $tresc) {
            if (! is_dir(dirname($kat . '/' . $nazwa))) {
                mkdir(dirname($kat . '/' . $nazwa), 0700, true);
            }
            file_put_contents($kat . '/' . $nazwa, $tresc . "\n");
        }
        try {
            return Wersja::zKatalogu($kat);
        } finally {
            helper('filesystem');
            delete_files($kat, true, false, true);
            rmdir($kat);
        }
    }

    public function testCommitZTagiem(): void
    {
        $this->assertSame('2026.12.1', $this->wersja([
            'HEAD' => 'ref: refs/heads/main', 'refs/heads/main' => self::A, 'refs/tags/2026.12.1' => self::A,
        ]));
    }

    public function testCommitPoWydaniuBierzeNajwyzszyTag(): void
    {
        $this->assertSame('2026.12.10+bbbbbbb', $this->wersja([
            'HEAD' => 'ref: refs/heads/main', 'refs/heads/main' => self::B,
            'refs/tags/2026.12.9' => self::A, 'refs/tags/2026.12.10' => self::C, 'refs/tags/test' => self::B,
        ]));
    }

    public function testPackedRefsITagZOpisem(): void
    {
        $this->assertSame('2027.1.1', $this->wersja([
            'HEAD'        => 'ref: refs/heads/main',
            'packed-refs' => "# pack-refs with: peeled\n" . self::A . " refs/heads/main\n" . self::B . " refs/tags/2027.1.1\n^" . self::A,
        ]));
    }

    public function testBezTagowIBezGita(): void
    {
        $this->assertSame('aaaaaaa', $this->wersja(['HEAD' => self::A]));
        $this->assertSame('nieznana', $this->wersja([]));
        $this->assertSame('nieznana', $this->wersja(['HEAD' => 'ref: refs/heads/brak']));
    }

    public function testStopkaPokazujeWersje(): void
    {
        $html = view('layouts/mcs', ['title' => 'T', 'navAktywny' => '', 'email' => 'a@example.net', 'rola' => 'operator'], ['saveData' => false]);

        $this->assertStringContainsString('wersja ' . Wersja::biezaca(), $html);
    }
}
