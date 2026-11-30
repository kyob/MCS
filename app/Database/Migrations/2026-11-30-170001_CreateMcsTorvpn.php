<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin torvpn — listy Tor exit / proxy-VPN (FireHOL) / chmury (AWS, GCP) pobierane raz na 12 h
 * do mcs_torvpn_wpisy; enrichment per IP na /ip/{ip} przez dopasowanie CIDR (inet <<).
 *
 * mcs_torvpn_stan     — jeden wiersz (id=1): harmonogram, wynik, liczniki per źródło.
 * mcs_torvpn_wpisy    — wpisy list (UNIQUE zrodlo+cidr/ip): kategoria (tor|proxy_vpn|hosting_aws|hosting_gcp).
 * mcs_torvpn_historia — dziennik przebiegów.
 * mcs_enrichment_torvpn — cache enrichment per IP (jak inne mcs_enrichment_*).
 */
class CreateMcsTorvpn extends Migration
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
            'wpisy'             => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_torvpn_stan', true);
        $this->db->table('mcs_torvpn_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'wpisy' => 0]);

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'zrodlo'     => ['type' => 'VARCHAR', 'constraint' => 32],
            'kategoria'  => ['type' => 'VARCHAR', 'constraint' => 32],
            'ip'         => ['type' => 'INET', 'null' => true],
            'cidr'       => ['type' => 'CIDR', 'null' => true],
            'nazwa'      => ['type' => 'VARCHAR', 'constraint' => 128, 'null' => true],
            'import_at'  => ['type' => 'TIMESTAMPTZ'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['zrodlo', 'cidr', 'ip']);
        $this->forge->addKey('kategoria');
        $this->forge->createTable('mcs_torvpn_wpisy', true);
        // GIN dla szybkiego dopasowania host(ip) << cidr — inet_ops wymaga btree_gin
        $this->db->query('CREATE EXTENSION IF NOT EXISTS btree_gin');
        $this->db->query('CREATE INDEX IF NOT EXISTS mcs_torvpn_wpisy_cidr_gin ON mcs_torvpn_wpisy USING gin (cidr inet_ops)');

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'started_at' => ['type' => 'TIMESTAMPTZ'],
            'zakonczono' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'status'     => ['type' => 'VARCHAR', 'constraint' => 16],
            'zrodla'     => ['type' => 'INT', 'default' => 0],
            'wpisy'      => ['type' => 'INT', 'default' => 0],
            'blad'       => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('started_at');
        $this->forge->createTable('mcs_torvpn_historia', true);

        $this->forge->addField([
            'ip' => ['type' => 'VARCHAR', 'constraint' => 45],
            'wynik_json' => ['type' => 'JSONB', 'null' => true],
            'raw_json' => ['type' => 'JSONB', 'null' => true],
            'zrodlo_danych' => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => 'db'],
            'checked_at' => ['type' => 'TIMESTAMPTZ', 'null' => false],
            'created_at' => ['type' => 'TIMESTAMPTZ', 'null' => false],
            'updated_at' => ['type' => 'TIMESTAMPTZ', 'null' => false],
        ]);
        $this->forge->addKey('ip', true);
        $this->forge->addKey('checked_at');
        $this->forge->createTable('mcs_enrichment_torvpn', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_enrichment_torvpn', true);
        $this->forge->dropTable('mcs_torvpn_historia', true);
        $this->forge->dropTable('mcs_torvpn_wpisy', true);
        $this->forge->dropTable('mcs_torvpn_stan', true);
    }
}
