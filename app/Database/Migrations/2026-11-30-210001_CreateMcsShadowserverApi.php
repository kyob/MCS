<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin shadowserver_api — raporty Shadowserver API v2 (transform.shadowserver.org/api2,
 * POST + HMAC2) dla własnego ASN, jako uzupełnienie importu IMAP (shadowserver).
 * Wymaga klucza API (rejestracja + weryfikacja ASN w Shadowserver).
 *
 * mcs_shadowserver_api_stan     — jeden wiersz (id=1): harmonogram, wynik, liczniki.
 * mcs_shadowserver_api_wiersze  — wiersze raportu scan (UNIQUE ip+port+tag+timestamp).
 * mcs_shadowserver_api_historia — dziennik przebiegów.
 */
class CreateMcsShadowserverApi extends Migration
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
            'wiersze'           => ['type' => 'INT', 'default' => 0],
            'incydenty'         => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_shadowserver_api_stan', true);
        $this->db->table('mcs_shadowserver_api_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'wiersze' => 0, 'incydenty' => 0]);

        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'auto_increment' => true],
            'ip'            => ['type' => 'VARCHAR', 'constraint' => 45],
            'port'          => ['type' => 'INT', 'null' => true],
            'protocol'      => ['type' => 'VARCHAR', 'constraint' => 8, 'null' => true],
            'tag'           => ['type' => 'VARCHAR', 'constraint' => 64, 'default' => ''],
            'timestamp'     => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => ''],
            'incydent_id'   => ['type' => 'BIGINT', 'null' => true],
            'pierwszy_raz'  => ['type' => 'TIMESTAMPTZ'],
            'payload_json'  => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['ip', 'port', 'tag', 'timestamp']);
        $this->forge->addKey('ip');
        $this->forge->createTable('mcs_shadowserver_api_wiersze', true);

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'started_at' => ['type' => 'TIMESTAMPTZ'],
            'zakonczono' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'status'     => ['type' => 'VARCHAR', 'constraint' => 16],
            'wiersze'    => ['type' => 'INT', 'default' => 0],
            'incydenty'  => ['type' => 'INT', 'default' => 0],
            'blad'       => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('started_at');
        $this->forge->createTable('mcs_shadowserver_api_historia', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_shadowserver_api_historia', true);
        $this->forge->dropTable('mcs_shadowserver_api_wiersze', true);
        $this->forge->dropTable('mcs_shadowserver_api_stan', true);
    }
}
