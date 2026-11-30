<?php

namespace App\Models;

/**
 * Cache lookup RIPEstat — nie łączy się z mcs_incydenty.
 */
class EnrichmentRipestatModel extends EnrichmentCacheModel
{
    protected $table         = 'mcs_enrichment_ripestat';
    protected $allowedFields = [
        'ip',
        'dane_json',
        'raw_json',
        'zrodlo_danych',
        'checked_at',
        'created_at',
        'updated_at',
    ];
}
