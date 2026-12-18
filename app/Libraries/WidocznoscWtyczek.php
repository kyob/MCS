<?php

namespace App\Libraries;

use App\Libraries\Enrichment\SpeedtestSerwis;
use App\Libraries\Enrichment\SprawdzPomiarySerwis;

/**
 * Które wtyczki wymagające klucza / pliku testowego są skonfigurowane.
 * Nieskonfigurowane nie mają zakładek w UI (poza panelem wtyczek).
 */
final class WidocznoscWtyczek
{
    /**
     * Pozycje menu przeglądu zależne od konfiguracji.
     *
     * @return array{speedtest: bool, sprawdz_pomiary: bool, threatfox: bool}
     */
    public static function menu(): array
    {
        return [
            'speedtest' => self::bezpiecznie(static fn (): bool => (new SpeedtestSerwis())->tryb() !== 'brak_konfiguracji'),
            'sprawdz_pomiary' => self::bezpiecznie(static fn (): bool => (new SprawdzPomiarySerwis())->tryb() !== 'brak_konfiguracji'),
            'threatfox' => self::bezpiecznie(static fn (): bool => trim(OpcjeMcs::tekst('mcs.threatfox.authKey'), " \t\n\r\0\x0B'\"") !== ''),
            'genieacs_cve' => self::bezpiecznie(static fn (): bool => trim(OpcjeMcs::tekst('mcs.genieacs.nbi'), " \t\n\r\0\x0B'\"") !== ''),
            'ioda' => true, // IODA: darmowe API, bez klucza
            'rpki' => true, // RPKI: RIPEstat bez klucza
            'ptr_check' => true, // PTR: czyste DNS, bez klucza
            'ripe_audit' => true, // RIPE DB + RIPEstat, bez klucza
            'siec_skan' => true, // własne gniazda, bez klucza
            'shadowserver_api' => self::bezpiecznie(static fn (): bool => \McsPluginy\shadowserver_api\Klient::fromOpcje()->maKlucz()),
        ];
    }

    /**
     * Błąd odczytu konfiguracji nie może ukryć zakładki ani wywrócić strony.
     *
     * @param callable(): bool $sprawdz
     */
    private static function bezpiecznie(callable $sprawdz): bool
    {
        try {
            return $sprawdz();
        } catch (\Throwable) {
            return true;
        }
    }
}
