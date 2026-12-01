<?php

namespace McsPluginy\shadowserver_api;

use App\Libraries\PluginOpisPolaczenia;
use App\Libraries\SourcePluginInterface;
use App\Models\PluginModel;
use RuntimeException;

/**
 * Plugin Shadowserver API v2 — raporty (reports/query) dla własnego ASN przez
 * transform.shadowserver.org/api2 (POST + HMAC2), jako uzupełnienie IMAP.
 * Wymaga klucza API (rejestracja + weryfikacja ASN w Shadowserver). Bez klucza: pominięte.
 */
class Plugin implements SourcePluginInterface
{
    public const ATRYBUCJA = '© The Shadowserver Foundation';

    private ?Serwis $serwis;

    private ?string $pominiecie = null;

    public function __construct(?Serwis $serwis = null)
    {
        $this->serwis = $serwis;
    }

    public function zrodlo(): string
    {
        return Serwis::ZRODLO;
    }

    public function pobierz(): void
    {
        $this->pominiecie = null;
        $wynik            = $this->serwis()->uruchom();
        if ($wynik['status'] === 'pominieto') {
            $this->pominiecie = $wynik['msg'];
            $this->aktualizujHealth(true, $wynik['msg']);

            return;
        }
        $ok = $wynik['status'] === 'ok';
        $this->aktualizujHealth($ok, $wynik['msg']);
        if (! $ok) {
            throw new RuntimeException($wynik['msg']);
        }
    }

    public function komunikatPominiecia(): ?string
    {
        return $this->pominiecie;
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

        return ['ok' => (bool) ($ok ?? false), 'msg' => $msg !== '' ? $msg : 'brak przebiegu (klucz API?)'];
    }

    public function opisPolaczenia(): array
    {
        $maKlucz = (new Klient())->maKlucz();

        return PluginOpisPolaczenia::plikIKanal(
            '',
            'Shadowserver API v2 (transform.shadowserver.org/api2, POST + HMAC2)',
            'https://transform.shadowserver.org/api2',
            $maKlucz,
            'https',
            'HTTPS',
            [
                PluginOpisPolaczenia::pozycja('Klucz API', $maKlucz ? 'ustawiony' : 'BRAK (przycisk Klucz: apiKey + apiSecret)', $maKlucz, $maKlucz),
                PluginOpisPolaczenia::pozycja('Wywołania', 'test/ping + reports/query (asn, ostatnie 7 dni)', false, true),
                PluginOpisPolaczenia::pozycja('Harmonogram', 'raz na 12 h', false, true),
            ],
        );
    }

    private function serwis(): Serwis
    {
        return $this->serwis ??= new Serwis();
    }

    private function aktualizujHealth(bool $ok, string $msg): void
    {
        model(PluginModel::class)->update($this->zrodlo(), [
            'health_ok'  => $ok,
            'health_msg' => mb_substr($msg, 0, 500),
            'health_at'  => gmdate('Y-m-d H:i:sP'),
        ]);
    }
}
