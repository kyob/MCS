<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * Podatne CPE klienta (genieacs_cve) dla karty IP.
 * Producent pochodzi z inwentarza urządzeń (mcs_genieacs_cve_urzadzenia) —
 * w mcs_genieacs_cve_trafienia tej kolumny nie ma.
 */
final class CpeTrafienia
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? \Config\Database::connect();
    }

    /**
     * @return list<array{device_id: string, model: string, producent: ?string, firmware: string, cve: string, kev: bool, epss_score: ?float}>
     */
    public function dlaIp(string $ip): array
    {
        return $this->db->table('mcs_genieacs_cve_trafienia t')
            ->select('t.device_id, t.model, u.producent, t.firmware, t.cve, t.kev, t.epss_score')
            ->join('mcs_genieacs_cve_urzadzenia u', 'u.device_id = t.device_id', 'left')
            ->where('t.external_ip', $ip)
            ->where('t.aktywne', true)
            ->orderBy('t.kev', 'DESC')
            ->orderBy('t.epss_score', 'DESC')
            ->limit(50)
            ->get()->getResultArray();
    }
}
