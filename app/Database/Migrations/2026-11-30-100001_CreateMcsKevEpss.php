<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin kev_epss — CISA KEV (Known Exploited Vulnerabilities) + FIRST EPSS.
 * Oba źródła publiczne, bez klucza API. Pobierane raz na dobę.
 *
 * mcs_kev_epss_stan     — jeden wiersz (id=1): harmonogram, backoff, wynik.
 * mcs_kev_epss          — aktualny katalog CVE z flagą KEV i score EPSS (UNIQUE cve).
 * mcs_kev_epss_historia — dziennik przebiegów.
 */
class CreateMcsKevEpss extends Migration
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
            'rekordy_kev'       => ['type' => 'INT', 'default' => 0],
            'rekordy_epss'      => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_kev_epss_stan', true);
        $this->db->table('mcs_kev_epss_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'rekordy_kev' => 0, 'rekordy_epss' => 0]);

        $this->forge->addField([
            'cve'                 => ['type' => 'VARCHAR', 'constraint' => 32],
            'kev'                 => ['type' => 'BOOLEAN', 'default' => false],
            'kev_date_released'   => ['type' => 'DATE', 'null' => true],
            'kev_due_date'        => ['type' => 'DATE', 'null' => true],
            'kev_vulnerability'   => ['type' => 'TEXT', 'null' => true],
            'kev_action'          => ['type' => 'TEXT', 'null' => true],
            'kev_ransomware'      => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'Unknown'],
            'epss_score'          => ['type' => 'NUMERIC', 'constraint' => '6,5', 'null' => true],
            'epss_percentile'     => ['type' => 'NUMERIC', 'constraint' => '6,5', 'null' => true],
            'cwes'                => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'ostatni_import_at'   => ['type' => 'TIMESTAMPTZ', 'null' => true],
        ]);
        $this->forge->addKey('cve', true);
        $this->forge->addKey('kev');
        $this->forge->addKey('epss_score');
        $this->forge->createTable('mcs_kev_epss', true);

        $this->forge->addField([
            'id'        => ['type' => 'BIGINT', 'auto_increment' => true],
            'at'        => ['type' => 'TIMESTAMPTZ'],
            'zdarzenie' => ['type' => 'VARCHAR', 'constraint' => 24],
            'opis'      => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('at');
        $this->forge->createTable('mcs_kev_epss_historia', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_kev_epss_historia', true);
        $this->forge->dropTable('mcs_kev_epss', true);
        $this->forge->dropTable('mcs_kev_epss_stan', true);
    }
}
