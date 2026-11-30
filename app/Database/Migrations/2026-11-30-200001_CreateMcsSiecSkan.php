<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin siec_skan — skan własnych adresów (CIDR z opcji mcs.siecSkan.cidry, tylko nasz AS)
 * na narażone usługi: open resolver (53), open relay (25), monlist NTP (123/udp),
 * SNMP community public (161/udp), Redis bez auth (6379), Memcached (11211).
 * Wykrycia → incydenty.
 *
 * mcs_siec_skan_stan     — jeden wiersz (id=1): harmonogram, backoff, wynik, liczniki.
 * mcs_siec_skan_wyniki   — stan per ip+usluga (UNIQUE ip,usluga): otwarta, szczegoly, incydent_id.
 * mcs_siec_skan_historia — dziennik przebiegów.
 */
class CreateMcsSiecSkan extends Migration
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
            'wykrycia'          => ['type' => 'INT', 'default' => 0],
            'sprawdzone'        => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_siec_skan_stan', true);
        $this->db->table('mcs_siec_skan_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'wykrycia' => 0, 'sprawdzone' => 0]);

        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'auto_increment' => true],
            'ip'            => ['type' => 'INET'],
            'usluga'        => ['type' => 'VARCHAR', 'constraint' => 24], // open_resolver | open_relay | ntp_monlist | snmp_public | redis_noauth | memcached
            'otwarta'       => ['type' => 'BOOLEAN', 'default' => false],
            'szczegoly'     => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'incydent_id'   => ['type' => 'BIGINT', 'null' => true],
            'sprawdzone_at' => ['type' => 'TIMESTAMPTZ'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['ip', 'usluga']);
        $this->forge->addKey('otwarta');
        $this->forge->createTable('mcs_siec_skan_wyniki', true);

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'started_at' => ['type' => 'TIMESTAMPTZ'],
            'zakonczono' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'status'     => ['type' => 'VARCHAR', 'constraint' => 16],
            'sprawdzone' => ['type' => 'INT', 'default' => 0],
            'wykrycia'   => ['type' => 'INT', 'default' => 0],
            'blad'       => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('started_at');
        $this->forge->createTable('mcs_siec_skan_historia', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_siec_skan_historia', true);
        $this->forge->dropTable('mcs_siec_skan_wyniki', true);
        $this->forge->dropTable('mcs_siec_skan_stan', true);
    }
}
