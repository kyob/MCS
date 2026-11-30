<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin genieacs_cve — inwentarz CPE z GenieACS (TR-069) dopasowany do mcs_kev_epss.
 *
 * mcs_genieacs_cve_stan        — jeden wiersz (id=1): harmonogram, wynik.
 * mcs_genieacs_cve_urzadzenia  — aktualny inwentarz CPE (UNIQUE device_id), ostatni seen.
 * mcs_genieacs_cve_trafienia   — CPE klienta z CVE >= progu EPSS lub w KEV (UNIQUE device_id+cve).
 * mcs_genieacs_cve_historia    — dziennik przebiegów.
 */
class CreateMcsGenieacsCve extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'default' => 1],
            'ostatnia_proba_at' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'ostatnie_ok_at'    => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'nastepne_po'       => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'bledy_z_rzedu'     => ['type' => 'INT', 'default' => 0],
            'wynik'             => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'brak'],
            'wynik_at'          => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'urzadzenia'        => ['type' => 'INT', 'default' => 0],
            'trafienia'         => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_genieacs_cve_stan', true);
        $this->db->table('mcs_genieacs_cve_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'urzadzenia' => 0, 'trafienia' => 0]);

        $this->forge->addField([
            'device_id'        => ['type' => 'VARCHAR', 'constraint' => 255],
            'oui'              => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => ''],
            'producent'        => ['type' => 'VARCHAR', 'constraint' => 128, 'default' => ''],
            'model'            => ['type' => 'VARCHAR', 'constraint' => 128, 'default' => ''],
            'firmware'         => ['type' => 'VARCHAR', 'constraint' => 128, 'default' => ''],
            'external_ip'      => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'serial'           => ['type' => 'VARCHAR', 'constraint' => 64, 'default' => ''],
            'ostatni_seen_at'  => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'trafienia_cve'    => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('device_id', true);
        $this->forge->addKey('external_ip');
        $this->forge->createTable('mcs_genieacs_cve_urzadzenia', true);

        $this->forge->addField([
            'id'              => ['type' => 'BIGINT', 'auto_increment' => true],
            'device_id'       => ['type' => 'VARCHAR', 'constraint' => 255],
            'cve'             => ['type' => 'VARCHAR', 'constraint' => 32],
            'external_ip'     => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'model'           => ['type' => 'VARCHAR', 'constraint' => 128, 'default' => ''],
            'firmware'        => ['type' => 'VARCHAR', 'constraint' => 128, 'default' => ''],
            'kev'             => ['type' => 'BOOLEAN', 'default' => false],
            'epss_score'     => ['type' => 'NUMERIC', 'constraint' => '6,5', 'null' => true],
            'kategoria'       => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => 'cpe_cve'],
            'aktywne'         => ['type' => 'BOOLEAN', 'default' => true],
            'pierwsze_at'     => ['type' => 'TIMESTAMPTZ'],
            'ostatnie_at'     => ['type' => 'TIMESTAMPTZ'],
            'zdjete_at'       => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'incydent_id'     => ['type' => 'BIGINT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['device_id', 'cve']);
        $this->forge->addKey('aktywne');
        $this->forge->addKey('external_ip');
        $this->forge->addKey('kev');
        $this->forge->createTable('mcs_genieacs_cve_trafienia', true);

        $this->forge->addField([
            'id'        => ['type' => 'BIGINT', 'auto_increment' => true],
            'at'        => ['type' => 'TIMESTAMPTZ'],
            'zdarzenie' => ['type' => 'VARCHAR', 'constraint' => 24],
            'opis'      => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('at');
        $this->forge->createTable('mcs_genieacs_cve_historia', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_genieacs_cve_historia', true);
        $this->forge->dropTable('mcs_genieacs_cve_trafienia', true);
        $this->forge->dropTable('mcs_genieacs_cve_urzadzenia', true);
        $this->forge->dropTable('mcs_genieacs_cve_stan', true);
    }
}
