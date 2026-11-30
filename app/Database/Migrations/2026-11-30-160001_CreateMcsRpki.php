<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin rpki — walidacja ROA (RIPEstat rpki-validation, routinator) + widoczność RIS
 * dla każdego prefiksu własnego AS (as_cidry). RPKI invalid / prefiks niewidoczny → incydent.
 *
 * mcs_rpki_stan      — jeden wiersz (id=1): harmonogram, backoff, wynik, liczniki.
 * mcs_rpki_prefiksy  — stan per prefiks (UNIQUE prefix): rpki_status, announced, ris_peers, aktywny problem.
 * mcs_rpki_historia  — dziennik przebiegów.
 */
class CreateMcsRpki extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'default' => 1],
            'ostatnia_proba_at' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'ostatnie_ok_at'    => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'nastepne_po'       => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'bledy_z_rzedu'     => ['type' => 'INT', 'default' => 0],
            'ostatni_blad'      => ['type' => 'TEXT', 'null' => true],
            'ostatni_blad_at'   => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'wynik'             => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'brak'],
            'wynik_at'          => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'problemy'          => ['type' => 'INT', 'default' => 0],
            'prefiksy'          => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_rpki_stan', true);
        $this->db->table('mcs_rpki_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'problemy' => 0, 'prefiksy' => 0]);

        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'auto_increment' => true],
            'prefix'        => ['type' => 'VARCHAR', 'constraint' => 64],
            'rpki_status'   => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true],
            'roa_origin'    => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
            'roa_maxlen'    => ['type' => 'INT', 'null' => true],
            'announced'     => ['type' => 'BOOLEAN', 'null' => true],
            'ris_peers'     => ['type' => 'INT', 'null' => true],
            'ris_total'     => ['type' => 'INT', 'null' => true],
            'problem'       => ['type' => 'BOOLEAN', 'default' => false],
            'problem_opis'  => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'incydent_id'   => ['type' => 'BIGINT', 'null' => true],
            'sprawdzone_at' => ['type' => 'TIMESTAMPTZ'],
            'payload_json'  => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['prefix']);
        $this->forge->addKey('problem');
        $this->forge->createTable('mcs_rpki_prefiksy', true);

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'started_at' => ['type' => 'TIMESTAMPTZ'],
            'zakonczono' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'status'     => ['type' => 'VARCHAR', 'constraint' => 16],
            'prefiksy'   => ['type' => 'INT', 'default' => 0],
            'problemy'   => ['type' => 'INT', 'default' => 0],
            'blad'       => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('started_at');
        $this->forge->createTable('mcs_rpki_historia', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_rpki_historia', true);
        $this->forge->dropTable('mcs_rpki_prefiksy', true);
        $this->forge->dropTable('mcs_rpki_stan', true);
    }
}
