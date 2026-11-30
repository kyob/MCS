<?php

namespace App\Models;

/**
 * Cache lookup Tor/VPN/hosting — nie łączy się z mcs_incydenty.
 */
class EnrichmentTorvpnModel extends EnrichmentCacheModel
{
    protected $table         = 'mcs_enrichment_torvpn';
    protected $allowedFields = [
        'ip',
        'wynik_json',
        'raw_json',
        'zrodlo_danych',
        'checked_at',
        'created_at',
        'updated_at',
    ];
}
