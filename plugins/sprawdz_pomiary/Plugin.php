<?php

namespace McsPluginy\sprawdz_pomiary;

use App\Libraries\BladUi;
use App\Libraries\Enrichment\SprawdzPomiarySerwis;
use App\Libraries\ImportKoperta;
use App\Libraries\PluginOpisPolaczenia;
use App\Libraries\SourcePluginInterface;
use App\Models\PluginModel;
use RuntimeException;

/**
 * Plugin enrichment „Sprawdź łącze” — pomiary prędkości klientów z zewnętrznej apki (API JSON).
 *
 * Historia: mcs_sprawdz_pomiary. Po sync dodatkowo alerty() → incydenty klient/sieć
 * (podmiot_typ 'klient'/'siec' — poza badge). UX: /dashboard/pomiary (KPI + tabela z LEFT JOIN do mcs_enrichment_lms).
 *
 * Tryby pobierz() (priorytet):
 * 1) fixture JSON — mcs.sprawdzPomiary.fixturePath
 * 2) API — mcs.sprawdzPomiary.url + mcs.sprawdzPomiary.token (Bearer)
 */
class Plugin implements SourcePluginInterface
{
    private ImportKoperta $koperta;
    private SprawdzPomiarySerwis $serwis;

    public function __construct(
        ?ImportKoperta $koperta = null,
        ?SprawdzPomiarySerwis $serwis = null,
    ) {
        $this->koperta = $koperta ?? new ImportKoperta();
        $this->serwis  = $serwis ?? new SprawdzPomiarySerwis();
    }

    public function zrodlo(): string
    {
        return 'sprawdz_pomiary';
    }

    public function pobierz(): void
    {
        $checksum = $this->serwis->checksumZrodel();
        $importId = $this->koperta->rozpocznij($this->zrodlo(), $checksum, null, [
            'opis' => 'import pomiarów z apki Sprawdź łącze',
        ]);
        if ($importId === null) {
            $this->aktualizujHealth(true, 'pominięto (duplikat przebiegu)');

            return;
        }

        $bladZapisany = false;
        try {
            $wynik = $this->serwis->sync();
            if (! $wynik['ok']) {
                $msg = (string) ($wynik['blad'] ?? 'błąd importu pomiarów');
                $this->koperta->zakonczBlad($importId, $msg);
                $this->aktualizujHealth(false, $msg);
                $bladZapisany = true;
                throw new RuntimeException($msg);
            }

            $trybEtykieta = match ((string) $wynik['tryb']) {
                'fixture' => 'plik testowy',
                'api'     => 'API Sprawdź łącze',
                default   => (string) $wynik['tryb'],
            };
            $msg          = sprintf(
                'import pomiarów OK (tryb=%s, zapisano=%d, pominięto=%d)',
                $trybEtykieta,
                $wynik['zapisano'],
                $wynik['pominieto'],
            );
            $this->koperta->zakonczOk($importId, [
                'tryb'      => $wynik['tryb'],
                'zapisano'  => $wynik['zapisano'],
                'pominieto' => $wynik['pominieto'],
            ]);
            // Alerty po udanym sync — błąd alertów NIE oznacza błędu importu.
            try {
                $alerty = $this->serwis->alerty();
                $msg   .= sprintf(', alerty: klienci=%d, sieci=%d', $alerty['klienci'], $alerty['sieci']);
            } catch (\Throwable $e) {
                log_message('error', BladUi::komunikat($e, 'sprawdz_pomiary alerty'));
                $msg .= ', alerty: błąd';
            }
            $this->aktualizujHealth(true, $msg);
        } catch (\Throwable $e) {
            if ($bladZapisany) {
                throw $e;
            }
            try {
                $this->koperta->zakonczBlad($importId, $e->getMessage());
            } catch (\Throwable $eZapis) {
                log_message('error', 'pobierz ' . $this->zrodlo() . ': zapis błędu importu nieudany: ' . $eZapis->getMessage());
            }
            try {
                $this->aktualizujHealth(false, BladUi::komunikat($e, 'pobierz ' . $this->zrodlo()));
            } catch (\Throwable $eHealth) {
                log_message('error', 'pobierz ' . $this->zrodlo() . ': zapis health nieudany: ' . $eHealth->getMessage());
            }
            throw $e;
        }
    }

    /**
     * @return array{ok: bool, msg: string}
     */
    public function health(): array
    {
        $wiersz = model(PluginModel::class)->find($this->zrodlo());
        if (! is_array($wiersz)) {
            return ['ok' => false, 'msg' => 'brak w rejestrze mcs_pluginy'];
        }

        $ok  = array_key_exists('health_ok', $wiersz) ? $wiersz['health_ok'] : null;
        $msg = (string) ($wiersz['health_msg'] ?? '');

        if ($msg === '' && $ok === null) {
            $msg = $this->opisKonfiguracji();
        }

        return [
            'ok'  => (bool) ($ok ?? false),
            'msg' => $msg !== '' ? $msg : 'brak przebiegu',
        ];
    }

    /**
     * @return array{
     *   skrot: string,
     *   tryb_aktywny: string,
     *   tryb_etykieta: string,
     *   pozycje: list<array{nazwa: string, wartosc: string, aktywna: bool, ustawiona: bool}>
     * }
     */
    public function opisPolaczenia(): array
    {
        return $this->serwis->opisPolaczenia();
    }

    private function opisKonfiguracji(): string
    {
        $tryb = $this->serwis->tryb();

        return match ($tryb) {
            'fixture' => 'gotowy plik testowy (mcs.sprawdzPomiary.fixturePath)',
            'api'     => 'gotowe API (mcs.sprawdzPomiary.url + token)',
            default   => 'brak konfiguracji — ustaw mcs.sprawdzPomiary.url + mcs.sprawdzPomiary.token albo fixturePath',
        };
    }

    private function aktualizujHealth(bool $ok, string $msg): void
    {
        model(PluginModel::class)->update($this->zrodlo(), [
            'health_ok'  => $ok,
            'health_msg' => PluginOpisPolaczenia::bezZargonu($msg),
            'health_at'  => gmdate('Y-m-d H:i:sP'),
        ]);
    }
}
