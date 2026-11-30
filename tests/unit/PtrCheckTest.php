<?php

use McsPluginy\ptr_check\Serwis;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class PtrCheckTest extends CIUnitTestCase
{
    private function serwis(array $ptrMapa, array $forwardMapa): Serwis
    {
        return new Serwis(
            null,
            null,
            null,
            null,
            static fn (): int => time(),
            static fn (): array => ['91.231.80.10'],
            static fn (string $ip) => $ptrMapa[$ip] ?? '',
            static fn (string $ptr) => $forwardMapa[$ptr] ?? '',
        );
    }

    public function testOkGdyForwardWracaNaTenSamIp(): void
    {
        $s = $this->serwis(
            ['91.231.80.10' => 'host-10.example.pl'],
            ['host-10.example.pl' => '91.231.80.10'],
        );
        $w = $s->sprawdzIp('91.231.80.10', time());

        $this->assertSame('ok', $w['status']);
        $this->assertSame('host-10.example.pl', $w['ptr']);
        $this->assertSame('91.231.80.10', $w['forward_ip']);
        $this->assertSame('', $w['problem_opis']);
    }

    public function testBrakPtrGdyResolverNicNieZwraca(): void
    {
        $s = $this->serwis(['91.231.80.10' => ''], []);
        $w = $s->sprawdzIp('91.231.80.10', time());

        $this->assertSame('brak_ptr', $w['status']);
        $this->assertSame('medium', $w['waga']);
        $this->assertSame('dns', $w['kategoria']);
        $this->assertNull($w['ptr']);
    }

    public function testMismatchGdyForwardWracaNaInnyIp(): void
    {
        $s = $this->serwis(
            ['91.231.80.10' => 'inny.example.pl'],
            ['inny.example.pl' => '91.231.80.99'],
        );
        $w = $s->sprawdzIp('91.231.80.10', time());

        $this->assertSame('mismatch', $w['status']);
        $this->assertSame('high', $w['waga']);
        $this->assertStringContainsString('91.231.80.99', $w['problem_opis']);
    }

    public function testBezForwardGdyPtrNieMaRekorduA(): void
    {
        $s = $this->serwis(
            ['91.231.80.10' => 'martwy.example.pl'],
            ['martwy.example.pl' => ''],
        );
        $w = $s->sprawdzIp('91.231.80.10', time());

        $this->assertSame('bez_forward', $w['status']);
        $this->assertSame('', $w['waga']);
        $this->assertNull($w['forward_ip']);
    }
}
