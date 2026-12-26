<?php

namespace App\Models;

use CodeIgniter\Model;

class ObserwacjaModel extends Model
{
    use FiltrCidrSql;

    protected $table            = 'mcs_obserwacje';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $allowedFields    = [
        'incydent_id',
        'import_id',
        'zaobserwowano_at',
        'payload_json',
        'id_w_zrodle',
    ];
    protected $useTimestamps = false;

    /**
     * Timeline obserwacji dla jednego incydentu (najnowsze pierwsze).
     *
     * @return list<array<string, mixed>>
     */
    public function dlaIncydentu(int $incydentId): array
    {
        if ($incydentId <= 0) {
            return [];
        }

        $wiersze = $this->where('incydent_id', $incydentId)
            ->orderBy('zaobserwowano_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->findAll();

        if (! is_array($wiersze)) {
            return [];
        }

        $lista = [];
        foreach ($wiersze as $wiersz) {
            $payload = $wiersz['payload_json'] ?? null;
            if (is_string($payload) && $payload !== '') {
                $decoded = json_decode($payload, true);
                $wiersz['payload'] = is_array($decoded) ? $decoded : null;
            } else {
                $wiersz['payload'] = null;
            }
            $lista[] = $wiersz;
        }

        return $lista;
    }

    /**
     * Trendy dzienne: unikalne widoczne incydenty aktywne w dniu (po obserwacjach).
     *
     * „Nowe” = dzień pierwszego widzenia; „powtarzające” = aktywne, znane wcześniej.
     *
     * Agregacja w SQL w jednym przebiegu (CTE + UNION ALL, działa też w SQLite) —
     * bez pobierania wierszy obserwacji do PHP (issue #441).
     *
     * @param list<list<string>>|null $grupyCidr  Grupy CIDR — AND między grupami, OR w grupie (filtr AS/CIDR jako warunek SQL).
     *
     * @return array{
     *   okno_dni: int,
     *   dni: list<array{
     *     dzien: string,
     *     incydenty: int,
     *     nowe: int,
     *     powtarzajace: int,
     *     zrodla: array<string, int>
     *   }>,
     *   zrodla_suma: array<string, int>,
     *   max_incydenty: int,
     *   suma_incydentow: int
     * }
     */
    public function trendyDzienne(
        int $oknoDni = 7,
        ?string $zrodlo = null,
        ?string $ip = null,
        ?string $kategoria = null,
        ?int $port = null,
        ?array $grupyCidr = null,
    ): array {
        $oknoDni = max(1, $oknoDni);
        $od      = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify("-{$oknoDni} days")
            ->format('Y-m-d H:i:s');

        $dzienObs      = $this->sqlDzien('o.zaobserwowano_at');
        $dzienPierwsze = $this->sqlDzien('i.pierwsze_widziane');

        // Jeden przebieg po obserwacjach: wiersz na (incydent, dzień). Źródło i „nowy” wynikają z tej pary.
        $baza = $this->builderTrendyBaza($od, $zrodlo, $ip, $kategoria, $port, $grupyCidr)
            ->select(
                "o.incydent_id AS id, {$dzienObs} AS dzien, i.zrodlo AS zrodlo, "
                . "CASE WHEN {$dzienPierwsze} = {$dzienObs} THEN 1 ELSE 0 END AS nowy",
                false,
            )
            ->groupBy('1, 2, 3, 4', false)
            ->getCompiledSelect();

        // Wiersze: z = dzień i źródło, d = dzień, s = źródło w oknie, n = łącznie.
        // Gałąź z typowanymi kolumnami musi być pierwsza (PostgreSQL ustala typy UNION parami).
        $wiersze = $this->db->query(
            "WITH t AS MATERIALIZED ({$baza}),
            u AS (SELECT id, zrodlo FROM t GROUP BY id, zrodlo)
            SELECT 'z' AS typ, dzien, zrodlo, COUNT(*) AS liczba, 0 AS nowe FROM t GROUP BY dzien, zrodlo
            UNION ALL SELECT 'd', dzien, NULL, COUNT(*), SUM(nowy) FROM t GROUP BY dzien
            UNION ALL SELECT 's', NULL, zrodlo, COUNT(*), 0 FROM u GROUP BY zrodlo
            UNION ALL SELECT 'n', NULL, NULL, COUNT(*), 0 FROM u",
        )->getResultArray();

        $poDniu         = [];
        $zrodlaSuma     = [];
        $sumaIncydentow = 0;
        foreach ($wiersze as $w) {
            $dzien  = substr((string) ($w['dzien'] ?? ''), 0, 10);
            $z      = trim((string) ($w['zrodlo'] ?? ''));
            $liczba = (int) ($w['liczba'] ?? 0);
            switch ($w['typ']) {
                case 'd':
                    $poDniu[$dzien]['incydenty'] = $liczba;
                    $poDniu[$dzien]['nowe']      = (int) ($w['nowe'] ?? 0);
                    break;
                case 'z':
                    if ($z !== '') {
                        $poDniu[$dzien]['zrodla'][$z] = $liczba;
                    }
                    break;
                case 's':
                    if ($z !== '') {
                        $zrodlaSuma[$z] = $liczba;
                    }
                    break;
                default:
                    $sumaIncydentow = $liczba;
            }
        }

        // Wypełnij ciągłe okno (UTC), także dni bez obserwacji — bez pustego „vanity chart”.
        $dzisiaj = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $dni     = [];
        $maxInc  = 0;
        for ($i = $oknoDni - 1; $i >= 0; $i--) {
            $dzien = $dzisiaj->modify("-{$i} days")->format('Y-m-d');
            $raw   = ($poDniu[$dzien] ?? []) + ['incydenty' => 0, 'nowe' => 0, 'zrodla' => []];
            $incN  = $raw['incydenty'];
            $noweN = $raw['nowe'];
            $powtN = max(0, $incN - $noweN);
            $zrodlaDnia = $raw['zrodla'];
            ksort($zrodlaDnia);
            $maxInc = max($maxInc, $incN);
            $dni[]  = [
                'dzien'        => $dzien,
                'incydenty'    => $incN,
                'nowe'         => $noweN,
                'powtarzajace' => $powtN,
                'zrodla'       => $zrodlaDnia,
            ];
        }

        ksort($zrodlaSuma); // remisy alfabetycznie, niezależnie od kolejności wierszy z bazy
        arsort($zrodlaSuma, SORT_NUMERIC);

        return [
            'okno_dni'        => $oknoDni,
            'dni'             => $dni,
            'zrodla_suma'     => $zrodlaSuma,
            'max_incydenty'   => $maxInc,
            'suma_incydentow' => $sumaIncydentow,
        ];
    }

    /**
     * Builder bazowy dla trendów: obserwacje w oknie + join do widocznych incydentów IP + filtry.
     *
     * @param list<list<string>>|null $grupyCidr
     *
     * @return object Query Builder (świeża instancja per wywołanie)
     */
    private function builderTrendyBaza(
        string $od,
        ?string $zrodlo,
        ?string $ip,
        ?string $kategoria,
        ?int $port,
        ?array $grupyCidr,
    ) {
        $builder = $this->db->table($this->table . ' AS o')
            ->join('mcs_incydenty AS i', 'i.id = o.incydent_id', 'inner')
            ->join('mcs_pluginy AS p', 'p.zrodlo = i.zrodlo', 'left')
            ->where('i.podmiot_typ', 'ip')
            ->where('i.podmiot !=', '')
            ->where('i.ukryty_w_ui', false)
            ->where('o.zaobserwowano_at >=', $od)
            ->groupStart()
                ->where('p.ukryty_w_ui', false)
                ->orWhere('p.zrodlo', null)
            ->groupEnd();

        if ($zrodlo !== null && $zrodlo !== '') {
            $builder->where('i.zrodlo', $zrodlo);
        }
        if ($ip !== null && $ip !== '') {
            $builder->where('i.podmiot', $ip);
        }
        if ($kategoria !== null && $kategoria !== '') {
            $builder->where('i.kategoria', $kategoria);
        }
        if ($port !== null && $port > 0) {
            $builder->where('i.port', $port);
        }
        $grupy = $this->oczyscGrupyCidr($grupyCidr);
        if ($grupy !== []) {
            $builder->where($this->sqlAdresWGrupachCidr('i.podmiot', $grupy, 'mcs_incydenty', 'podmiot', "podmiot_typ = 'ip'"), null, false);
        }

        return $builder;
    }

    /**
     * Wyrażenie SQL dnia (UTC) z kolumny timestamp.
     * PostgreSQL: date_trunc('day', …); SQLite (testy): substr tekstu (YYYY-MM-DD…).
     */
    private function sqlDzien(string $kolumna): string
    {
        if ($this->db->getPlatform() === 'Postgre') {
            return "date_trunc('day', {$kolumna})::date";
        }

        return "substr(CAST({$kolumna} AS TEXT), 1, 10)";
    }
}
