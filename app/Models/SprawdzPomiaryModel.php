<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Historia pomiarów prędkości z apki „Sprawdź łącze” — nie łączy się z mcs_incydenty.
 *
 * Upsert idempotentny po PK `zrodlo_id` (batch INSERT … ON CONFLICT, działa w PostgreSQL i SQLite).
 */
class SprawdzPomiaryModel extends Model
{
    protected $table            = 'mcs_sprawdz_pomiary';
    protected $primaryKey       = 'zrodlo_id';
    protected $useAutoIncrement = false;
    protected $returnType       = 'array';
    protected $useTimestamps    = false;
    protected $allowedFields    = [
        'zrodlo_id',
        'zmierzono_at',
        'ip',
        'down_mbps',
        'up_mbps',
        'plan',
        'pct_down',
        'pct_up',
        'ok',
        'env_conn',
        'env_link',
        'env_quiet',
        'mobile',
        'report_id',
        'lat_idle_ms',
        'lat_down_ms',
        'lat_up_ms',
        'jitter_ms',
        'przerwy',
        'proby',
        'raw_json',
        'created_at',
    ];

    /**
     * Najwyższe zrodlo_id w tabeli (0 gdy pusta) — punkt startowy kolejnego syncu.
     */
    public function maxZrodloId(): int
    {
        $wiersz = $this->selectMax('zrodlo_id', 'mx')->first();

        return (int) ($wiersz['mx'] ?? 0);
    }

    /**
     * Batch upsert po `zrodlo_id`: jedno INSERT … ON CONFLICT (zrodlo_id) DO UPDATE na partię 500.
     * Przy konflikcie PK wszystkie pola poza kluczem są nadpisywane (ponowny sync nie dubluje).
     *
     * @param list<array<string, mixed>> $wiersze  każdy z kluczem zrodlo_id i polami z $allowedFields
     */
    public function upsertWiele(array $wiersze): void
    {
        if ($wiersze === []) {
            return;
        }
        // dedup po zrodlo_id (ostatni wygrywa) — duplikat w jednym batch rzuciłby błąd
        $poKluczu = [];
        foreach ($wiersze as $w) {
            if (isset($w['zrodlo_id'])) {
                $poKluczu[(int) $w['zrodlo_id']] = $w;
            }
        }
        $wiersze = array_values($poKluczu);
        if ($wiersze === []) {
            return;
        }

        $t = $this->db->prefixTable($this->table);
        foreach (array_chunk($wiersze, 500) as $partia) {
            $kolumny = [];
            foreach ($partia as $w) {
                foreach (array_keys($w) as $k) {
                    $kolumny[$k] = true;
                }
            }
            $kolumny = array_keys($kolumny);
            $doZmiany = array_values(array_diff($kolumny, ['zrodlo_id']));

            $sql = 'INSERT INTO ' . $t . ' (' . implode(', ', $kolumny) . ') VALUES ';
            $params = [];
            $grupy  = [];
            foreach ($partia as $w) {
                $ph = [];
                foreach ($kolumny as $k) {
                    $ph[]     = '?';
                    $params[] = $w[$k] ?? null;
                }
                $grupy[] = '(' . implode(', ', $ph) . ')';
            }
            $sql .= implode(', ', $grupy);
            $sql .= ' ON CONFLICT (zrodlo_id) DO UPDATE SET '
                . implode(', ', array_map(static fn (string $k): string => $k . ' = EXCLUDED.' . $k, $doZmiany));

            $this->db->query($sql, $params);
        }
    }

    /**
     * Retencja: usuwa wiersze starsze niż $dni dni. Zwraca liczbę usuniętych.
     */
    public function usunStarszeNiz(int $dni, ?string $przed = null): int
    {
        $przed ??= gmdate('Y-m-d H:i:s', time() - max(1, $dni) * 86400) . '+00';
        $this->db->table($this->table)->where('zmierzono_at <', $przed)->delete();

        return $this->db->affectedRows();
    }
}
