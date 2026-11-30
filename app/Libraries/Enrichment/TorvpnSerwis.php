<?php

namespace App\Libraries\Enrichment;

use App\Models\EnrichmentTorvpnModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Enrichment Tor/VPN/hosting per IP — lookup w mcs_torvpn_wpisy (listy z pluginu torvpn)
 * przez dopasowanie CIDR: host(ip) <<= cidr albo ip = wpis.ip.
 *
 * Cache TTL + wynik na żądanie; NIE zapisuje do mcs_incydenty / badge.
 * Szkielet sprawdz() jest w {@see EnrichmentSerwisBaza}.
 */
class TorvpnSerwis extends EnrichmentSerwisBaza
{
    private BaseConnection $db;

    public function __construct(
        ?EnrichmentTorvpnModel $model = null,
        ?int $cacheTtl = null,
        ?string $fixturePath = null,
        ?BaseConnection $db = null,
    ) {
        $this->db = $db ?? Database::connect();
        $this->ustawCache(
            $model ?? model(EnrichmentTorvpnModel::class),
            $cacheTtl,
            $fixturePath,
            'mcs.torvpn.cacheTtl',
            'mcs.torvpn.fixturePath',
        );
    }

    /**
     * Źródło = lokalna baza list (mcs_torvpn_wpisy) — zawsze dostępne.
     */
    protected function maZrodlo(): bool
    {
        return true;
    }

    protected function trybZrodla(): string
    {
        return 'db';
    }

    protected function trybBrak(): string
    {
        return 'brak_zrodla';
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
            return $this->odpowiedz(false, false, $this->trybFixture(), 'Fixture torvpn nie jest poprawnym JSON.', $ip, null);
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
        // host(ip::inet) <<= cidr — GIN index na cidr; bezpośrednie ip = wpis.ip
        $wiersze = $this->db->query(
            'SELECT zrodlo, kategoria, cidr, ip AS wpis_ip, nazwa FROM mcs_torvpn_wpisy WHERE host(?::inet)::inet <<= cidr OR ip = ?::inet ORDER BY kategoria LIMIT 20',
            [$ip, $ip],
        )->getResultArray();

        $trafienia = array_map(static fn (array $w): array => [
            'zrodlo'    => (string) $w['zrodlo'],
            'kategoria' => (string) $w['kategoria'],
            'cidr'      => $w['cidr'] !== null ? (string) $w['cidr'] : (string) $w['wpis_ip'],
            'nazwa'     => $w['nazwa'] !== null ? (string) $w['nazwa'] : null,
        ], $wiersze);

        $wynik = [
            'ip'        => $ip,
            'trafienia' => $trafienia,
            'czy_tor'   => (bool) array_filter($trafienia, static fn ($t) => $t['kategoria'] === 'tor'),
        ];
        $wiersz = $this->zapiszIZbuduj($ip, $wynik, $this->trybZrodla());

        return $this->odpowiedz(true, false, $this->trybZrodla(), null, $ip, $this->wierszDoWyniku($wiersz));
    }

    /**
     * @param array<string, mixed> $wynik
     *
     * @return array<string, mixed>
     */
    private function zapiszIZbuduj(string $ip, array $wynik, string $zrodlo): array
    {
        return $this->zapiszWiersz($ip, [
            'wynik_json'    => json_encode($wynik, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'raw_json'      => json_encode($wynik, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'zrodlo_danych' => $zrodlo,
            'checked_at'    => gmdate('Y-m-d H:i:sP'),
        ]);
    }

    /**
     * @param array<string, mixed> $wiersz
     *
     * @return array<string, mixed>
     */
    protected function wierszDoWyniku(array $wiersz): array
    {
        $wynik = $wiersz['wynik_json'] ?? null;
        if (is_string($wynik)) {
            $decoded = json_decode($wynik, true);
            $wynik   = is_array($decoded) ? $decoded : [];
        } elseif (! is_array($wynik)) {
            $wynik = [];
        }

        return [
            'ip'            => (string) ($wiersz['ip'] ?? ''),
            'wynik'         => $wynik,
            'zrodlo_danych' => $wiersz['zrodlo_danych'] ?? null,
            'checked_at'    => $wiersz['checked_at'] ?? null,
        ];
    }
}
