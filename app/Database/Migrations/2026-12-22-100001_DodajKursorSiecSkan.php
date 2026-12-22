<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin siec_skan: kursor porcjowania skanu. Skan idzie porcjami w kolejnych
 * przebiegach crona (budżet czasu na przebieg), więc stan zapamiętuje ostatni
 * przeskanowany IP (kursor_ip) i początek bieżącego przebiegu (przebieg_od).
 */
class DodajKursorSiecSkan extends Migration
{
    private const KOLUMNY = [
        'kursor_ip'   => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
        'przebieg_od' => ['type' => 'TIMESTAMPTZ', 'null' => true],
    ];

    public function up()
    {
        $istniejace = $this->db->getFieldNames('mcs_siec_skan_stan');
        $nowe       = array_diff_key(self::KOLUMNY, array_flip($istniejace));
        if ($nowe !== []) {
            $this->forge->addColumn('mcs_siec_skan_stan', $nowe);
        }
    }

    public function down()
    {
        foreach (array_keys(self::KOLUMNY) as $k) {
            if ($this->db->fieldExists($k, 'mcs_siec_skan_stan')) {
                $this->forge->dropColumn('mcs_siec_skan_stan', $k);
            }
        }
    }
}
