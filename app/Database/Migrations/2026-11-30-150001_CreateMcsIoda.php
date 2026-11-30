<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin ioda — IODA (Georgia Tech) outage alerts dla własnego ASN i kraju.
 *
 * mcs_ioda_stan      — jeden wiersz (id=1): harmonogram, backoff, wynik, liczniki.
 * mcs_ioda_alerty    — alerty outage z IODA (unikat entity+datasource+from), aktywne/zdjęte, score, incydent.
 * mcs_ioda_historia  — dziennik przebiegów: pobrano / aktywne / nowe / zdjete / blad.
 */
class CreateMcsIoda extends Migration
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
            'aktywne_alerty'    => ['type' => 'INT', 'default' => 0],
            'alerty_razem'      => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_ioda_stan', true);
        $this->db->table('mcs_ioda_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'aktywne_alerty' => 0, 'alerty_razem' => 0]);

        $this->forge->addField([
            'id'              => ['type' => 'BIGINT', 'auto_increment' => true],
            'entity_typ'      => ['type' => 'VARCHAR', 'constraint' => 16],
            'entity_kod'      => ['type' => 'VARCHAR', 'constraint' => 32],
            'datasource'      => ['type' => 'VARCHAR', 'constraint' => 32],
            'event_from'      => ['type' => 'BIGINT'],
            'event_until'     => ['type' => 'BIGINT', 'null' => true],
            'score'           => ['type' => 'NUMERIC', 'null' => true],
            'severity'        => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true],
            'aktywne'         => ['type' => 'BOOLEAN', 'default' => true],
            'zdjete_at'       => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'pierwsze_at'     => ['type' => 'TIMESTAMPTZ'],
            'ostatnie_at'     => ['type' => 'TIMESTAMPTZ'],
            'incydent_id'     => ['type' => 'BIGINT', 'null' => true],
            'payload_json'    => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['entity_typ', 'entity_kod', 'datasource', 'event_from']);
        $this->forge->addKey('aktywne');
        $this->forge->createTable('mcs_ioda_alerty', true);

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'started_at' => ['type' => 'TIMESTAMPTZ'],
            'zakonczono' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'status'     => ['type' => 'VARCHAR', 'constraint' => 16],
            'pobrano'    => ['type' => 'INT', 'default' => 0],
            'aktywne'    => ['type' => 'INT', 'default' => 0],
            'nowe'       => ['type' => 'INT', 'default' => 0],
            'zdjete'     => ['type' => 'INT', 'default' => 0],
            'blad'       => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('started_at');
        $this->forge->createTable('mcs_ioda_historia', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_ioda_historia', true);
        $this->forge->dropTable('mcs_ioda_alerty', true);
        $this->forge->dropTable('mcs_ioda_stan', true);
    }
}
