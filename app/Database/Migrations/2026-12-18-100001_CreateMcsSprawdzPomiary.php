<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Historia pomiarów z apki „Sprawdź łącze” — poza indeksem incydentów / badge.
 */
class CreateMcsSprawdzPomiary extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'zrodlo_id' => [
                'type' => 'INT',
                'null' => false,
            ],
            'zmierzono_at' => [
                'type' => 'TIMESTAMPTZ',
                'null' => false,
            ],
            'ip' => [
                'type'       => 'VARCHAR',
                'constraint' => 45,
            ],
            'down_mbps' => [
                'type' => 'FLOAT',
                'null' => false,
            ],
            'up_mbps' => [
                'type' => 'FLOAT',
                'null' => false,
            ],
            'plan' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'pct_down' => [
                'type' => 'INT',
                'null' => true,
            ],
            'pct_up' => [
                'type' => 'INT',
                'null' => true,
            ],
            'ok' => [
                'type' => 'BOOLEAN',
                'null' => true,
            ],
            'env_conn' => [
                'type'       => 'VARCHAR',
                'constraint' => 16,
                'null'       => true,
            ],
            'env_link' => [
                'type'       => 'VARCHAR',
                'constraint' => 16,
                'null'       => true,
            ],
            'env_quiet' => [
                'type'       => 'VARCHAR',
                'constraint' => 16,
                'null'       => true,
            ],
            'mobile' => [
                'type' => 'BOOLEAN',
                'null' => true,
            ],
            'report_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'raw_json' => [
                'type' => 'JSONB',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'TIMESTAMPTZ',
                'null' => false,
            ],
        ]);
        $this->forge->addKey('zrodlo_id', true);
        $this->forge->addKey('ip');
        $this->forge->addKey('zmierzono_at');
        $this->forge->createTable('mcs_sprawdz_pomiary', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_sprawdz_pomiary', true);
    }
}
