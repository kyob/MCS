<?php

namespace App\Libraries;

use CodeIgniter\HTTP\IncomingRequest;

/**
 * Ślad audytowy zmian z panelu i CLI: kto, skąd, co.
 *
 * Poziom `notice`: produkcyjny próg logu (Config\Logger) go zapisuje.
 * Nigdy nie przekazuj tu haseł, tokenów ani kluczy.
 */
final class DziennikAudytu
{
    private const MAKS_DLUGOSC = 500;

    /**
     * @param array<string, scalar|null> $dane
     */
    public static function zapisz(string $akcja, array $dane = []): void
    {
        $msg = 'MCS ' . self::czysc($akcja);
        foreach ($dane + self::wykonawca() as $klucz => $wartosc) {
            if (is_bool($wartosc)) {
                $wartosc = $wartosc ? 'tak' : 'nie';
            }
            $msg .= ' ' . $klucz . '=' . self::czysc((string) $wartosc);
        }

        log_message('notice', $msg);
    }

    /**
     * @return array{wykonawca: string, ip_wykonawcy: string}
     */
    private static function wykonawca(): array
    {
        $request = service('request');
        if (! $request instanceof IncomingRequest) {
            return ['wykonawca' => 'cli', 'ip_wykonawcy' => '-'];
        }
        $email = (string) session()->get('mcs_user_email');

        return [
            'wykonawca'    => $email !== '' ? $email : '-',
            'ip_wykonawcy' => $request->getIPAddress(),
        ];
    }

    /**
     * Jedna linia logu: bez znaków sterujących i bez `{...}`.
     * Logger CodeIgniter podstawia np. `{env:database.default.password}` i `{post_vars}` w treści wpisu.
     */
    public static function czysc(string $wartosc): string
    {
        $wartosc = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $wartosc) ?? '';
        $wartosc = str_replace(['{', '}'], ['(', ')'], $wartosc);

        return mb_substr($wartosc, 0, self::MAKS_DLUGOSC);
    }
}
