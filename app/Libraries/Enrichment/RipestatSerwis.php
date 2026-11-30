<?php

namespace App\Libraries\Enrichment;

use App\Libraries\PluginOpisPolaczenia;
use App\Models\EnrichmentRipestatModel;

/**
 * Enrichment RIPEstat (stat.ripe.net) — darmowe API, bez klucza.
 * Cache TTL + lookup na żądanie. Świadomie NIE zapisuje do mcs_incydenty / badge.
 *
 * Szkielet sprawdz() jest w {@see EnrichmentSerwisBaza}; tu tylko klient,
 * konfiguracja (TTL/fixture) i mapowanie odpowiedzi.
 */
class RipestatSerwis extends EnrichmentSerwisBaza
{
    private RipestatClient $client;

    public function __construct(
        ?RipestatClient $client = null,
        ?EnrichmentRipestatModel $model = null,
        ?int $cacheTtl = null,
        ?string $fixturePath = null,
    ) {
        $this->client = $client ?? RipestatClient::fromEnv();
        $this->ustawCache(
            $model ?? model(EnrichmentRipestatModel::class),
            $cacheTtl,
            $fixturePath,
            'mcs.ripestat.cacheTtl',
            'mcs.ripestat.fixturePath',
        );
    }

    /**
     * RIPEstat nie wymaga klucza — źródło zawsze dostępne.
     */
    protected function maZrodlo(): bool
    {
        return true;
    }

    protected function trybZrodla(): string
    {
        return 'api';
    }

    protected function trybBrak(): string
    {
        return 'brak_zrodla';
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
        return PluginOpisPolaczenia::plikIKanal(
            $this->fixturePath,
            'RIPEstat stat.ripe.net (bez klucza)',
            'api',
            true,
            'https',
            'HTTPS',
            [
                PluginOpisPolaczenia::pozycja('Klucz API', 'nie wymagany', true, true),
                PluginOpisPolaczenia::pozycja(
                    'Cache TTL',
                    (string) $this->cacheTtl . ' s',
                    true,
                    $this->cacheTtl > 0,
                ),
            ],
        );
    }

    /**
     * @param array<string, mixed> $kontekst
     *
     * @return array{ok:bool,z_cache:bool,tryb:string,blad:?string,ip:string,wynik:?array<string,mixed>}
     */
    protected function zFixture(string $ip, array $kontekst): array
    {
        $raw = $this->wczytajFixtureRaw();
        if ($raw === null) {
            return $this->odpowiedz(false, false, $this->trybFixture(), 'Nie można odczytać fixturePath.', $ip, null);
        }
        $json = json_decode($raw, true);
        if (! is_array($json)) {
            return $this->odpowiedz(false, false, $this->trybFixture(), 'Fixture RIPEstat nie jest poprawnym JSON.', $ip, null);
        }

        $wiersz = $this->zapiszIZbuduj($ip, $json, $this->trybFixture());

        return $this->odpowiedz(true, false, $this->trybFixture(), null, $ip, $this->wierszDoWyniku($wiersz));
    }

    /**
     * @param array<string, mixed> $kontekst
     *
     * @return array{ok:bool,z_cache:bool,tryb:string,blad:?string,ip:string,wynik:?array<string,mixed>}
     */
    protected function zZrodla(string $ip, array $kontekst): array
    {
        $resp = $this->client->pobierz($ip);
        if (! $resp['ok']) {
            return $this->odpowiedz(false, false, $this->trybZrodla(), $resp['blad'] !== '' ? $resp['blad'] : 'Błąd RIPEstat', $ip, null);
        }

        $wiersz = $this->zapiszIZbuduj($ip, $resp['dane'], $this->trybZrodla());

        return $this->odpowiedz(true, false, $this->trybZrodla(), null, $ip, $this->wierszDoWyniku($wiersz));
    }

    /**
     * @param array<string, mixed> $dane pełna odpowiedź RIPEstat (per wywołanie)
     *
     * @return array<string, mixed>
     */
    private function zapiszIZbuduj(string $ip, array $dane, string $zrodlo): array
    {
        $wiersz = [
            'dane_json'     => json_encode($this->client->spłaszcz($dane), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'raw_json'      => json_encode($dane, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'zrodlo_danych' => $zrodlo,
            'checked_at'    => gmdate('Y-m-d H:i:sP'),
        ];

        return $this->zapiszWiersz($ip, $wiersz);
    }

    /**
     * @param array<string, mixed> $wiersz
     *
     * @return array<string, mixed>
     */
    protected function wierszDoWyniku(array $wiersz): array
    {
        $dane = $wiersz['dane_json'] ?? null;
        if (is_string($dane)) {
            $decoded = json_decode($dane, true);
            $dane    = is_array($decoded) ? $decoded : [];
        } elseif (! is_array($dane)) {
            $dane = [];
        }

        return [
            'ip'            => (string) ($wiersz['ip'] ?? ''),
            'dane'          => $dane,
            'zrodlo_danych' => $wiersz['zrodlo_danych'] ?? null,
            'checked_at'    => $wiersz['checked_at'] ?? null,
        ];
    }
}
