<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Pomiary klientów: czas reakcji (ping) bez obciążenia i pod obciążeniem oraz stabilność (30 s).
 */
class AddReakcjaToMcsSprawdzPomiary extends Migration
{
    private const KOLUMNY = [
        'lat_idle_ms' => ['type' => 'FLOAT', 'null' => true],
        'lat_down_ms' => ['type' => 'FLOAT', 'null' => true],
        'lat_up_ms'   => ['type' => 'FLOAT', 'null' => true],
        'jitter_ms'   => ['type' => 'FLOAT', 'null' => true],
        'przerwy'     => ['type' => 'INT', 'null' => true],
        'proby'       => ['type' => 'INT', 'null' => true],
    ];

    public function up()
    {
        $istniejace = $this->db->getFieldNames('mcs_sprawdz_pomiary');
        $nowe       = array_diff_key(self::KOLUMNY, array_flip($istniejace));
        if ($nowe !== []) {
            $this->forge->addColumn('mcs_sprawdz_pomiary', $nowe);
        }
    }

    public function down()
    {
        foreach (array_keys(self::KOLUMNY) as $k) {
            if ($this->db->fieldExists($k, 'mcs_sprawdz_pomiary')) {
                $this->forge->dropColumn('mcs_sprawdz_pomiary', $k);
            }
        }
    }
}
