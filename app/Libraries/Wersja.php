<?php

namespace App\Libraries;

/**
 * Wersja MCS z tagu git (`RRRR.MM.N`). Czyta pliki z `.git`, nie uruchamia programu `git`.
 *
 * `2026.12.1`          — wdrożony commit ma tag wydania
 * `2026.12.1+6ea2d3e`  — commit nowszy niż ostatnie wydanie
 * `6ea2d3e`            — brak tagów wydań
 * `nieznana`           — instalacja bez katalogu `.git`
 */
final class Wersja
{
    private const WZORZEC_TAGU = '/^\d{4}\.\d{1,2}\.\d+$/';

    private static ?string $biezaca = null;

    public static function biezaca(): string
    {
        return self::$biezaca ??= self::zKatalogu(ROOTPATH . '.git');
    }

    public static function zKatalogu(string $git): string
    {
        $head = self::czytaj($git . '/HEAD');
        $refy = self::spakowane($git . '/packed-refs');
        $sha  = $head;
        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            $sha = self::czytaj($git . '/' . $ref);
            $sha = $sha !== '' ? $sha : ($refy[$ref] ?? '');
        }
        if (preg_match('/^[0-9a-f]{40,64}$/', $sha) !== 1) {
            return 'nieznana';
        }

        $tagi = [];
        foreach ($refy as $ref => $cel) {
            if (str_starts_with($ref, 'refs/tags/')) {
                $tagi[substr($ref, 10)] = $cel;
            }
        }
        foreach (glob($git . '/refs/tags/*') ?: [] as $plik) {
            $tagi[basename($plik)] = self::czytaj($plik);
        }
        $tagi = array_filter($tagi, static fn ($t): bool => preg_match(self::WZORZEC_TAGU, (string) $t) === 1, ARRAY_FILTER_USE_KEY);
        uksort($tagi, static fn ($a, $b): int => version_compare((string) $b, (string) $a));

        $wydanie = array_search($sha, $tagi, true);
        if ($wydanie !== false) {
            return (string) $wydanie;
        }
        $skrot = substr($sha, 0, 7);

        return $tagi === [] ? $skrot : array_key_first($tagi) . '+' . $skrot;
    }

    /**
     * @return array<string, string> ref => commit
     */
    private static function spakowane(string $plik): array
    {
        $out  = [];
        $ref  = '';
        foreach (explode("\n", self::czytaj($plik)) as $linia) {
            if (str_starts_with($linia, '^') && $ref !== '') {
                $out[$ref] = substr($linia, 1); // tag z opisem: commit, na który wskazuje
            } elseif (preg_match('/^([0-9a-f]{40,64}) (\S+)$/', $linia, $m) === 1) {
                $ref       = $m[2];
                $out[$ref] = $m[1];
            }
        }

        return $out;
    }

    private static function czytaj(string $plik): string
    {
        return is_file($plik) && is_readable($plik) ? trim((string) file_get_contents($plik)) : '';
    }
}
