<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin ripe_audit — audyt obiektów RIPE DB dla ASN z opcji mcs.ripeAudit.asn
 * (puste = własny AS). Sprawdza: inetnum/route bez descr, route bez ROA / RPKI invalid,
 * brak abuse-c na org/aut-num. Problemy → incydenty.
 *
 * mcs_ripe_audit_stan     — jeden wiersz (id=1): harmonogram, backoff, wynik, liczniki, audytowany ASN.
 * mcs_ripe_audit_obiekty  — stan per obiekt (UNIQUE asn+typ+klucz): problem, opis, ROA, incydent_id.
 * mcs_ripe_audit_historia — dziennik przebiegów.
 */
class CreateMcsRipeAudit extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'default' => 1],
            'asn'               => ['type' => 'INT', 'default' => 0],
            'ostatnia_proba_at' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'ostatnie_ok_at'    => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'nastepne_po'       => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'bledy_z_rzedu'     => ['type' => 'INT', 'default' => 0],
            'ostatni_blad'      => ['type' => 'TEXT', 'null' => true],
            'ostatni_blad_at'   => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'wynik'             => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'brak'],
            'wynik_at'          => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'problemy'          => ['type' => 'INT', 'default' => 0],
            'obiekty'           => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_ripe_audit_stan', true);
        $this->db->table('mcs_ripe_audit_stan')->insert(['id' => 1, 'asn' => 0, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'problemy' => 0, 'obiekty' => 0]);

        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'auto_increment' => true],
            'asn'           => ['type' => 'INT'],
            'typ'           => ['type' => 'VARCHAR', 'constraint' => 16], // aut-num | organisation | inetnum | route
            'klucz'         => ['type' => 'VARCHAR', 'constraint' => 128], // AS198050 / 91.231.80.0/22 / nazwa zakresu
            'descr'         => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'abuse_c'       => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
            'roa_status'    => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true],
            'problem'       => ['type' => 'BOOLEAN', 'default' => false],
            'problem_opis'  => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'incydent_id'   => ['type' => 'BIGINT', 'null' => true],
            'sprawdzone_at' => ['type' => 'TIMESTAMPTZ'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['asn', 'typ', 'klucz']);
        $this->forge->addKey('problem');
        $this->forge->createTable('mcs_ripe_audit_obiekty', true);

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'started_at' => ['type' => 'TIMESTAMPTZ'],
            'zakonczono' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'status'     => ['type' => 'VARCHAR', 'constraint' => 16],
            'asn'        => ['type' => 'INT', 'default' => 0],
            'obiekty'    => ['type' => 'INT', 'default' => 0],
            'problemy'   => ['type' => 'INT', 'default' => 0],
            'blad'       => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('started_at');
        $this->forge->createTable('mcs_ripe_audit_historia', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_ripe_audit_historia', true);
        $this->forge->dropTable('mcs_ripe_audit_obiekty', true);
        $this->forge->dropTable('mcs_ripe_audit_stan', true);
    }
}
