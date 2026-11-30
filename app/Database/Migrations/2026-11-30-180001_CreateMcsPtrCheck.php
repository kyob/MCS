<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plugin ptr_check — walidacja PTR (reverse DNS) dla własnych adresów IP klientów
 * (mcs_enrichment_lms ∩ własne AS). Dla każdego IP: PTR (gethostbyaddr), potem forward
 * PTR → IP i porównanie. Status: ok / brak_ptr / mismatch. Problemy → incydenty.
 *
 * mcs_ptr_stan     — jeden wiersz (id=1): harmonogram, backoff, wynik, liczniki.
 * mcs_ptr_ip       — stan per IP (UNIQUE ip): ptr, forward, status, aktywny problem.
 * mcs_ptr_historia — dziennik przebiegów.
 */
class CreateMcsPtrCheck extends Migration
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
            'sprawdzone'        => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('mcs_ptr_stan', true);
        $this->db->table('mcs_ptr_stan')->insert(['id' => 1, 'wynik' => 'brak', 'bledy_z_rzedu' => 0, 'problemy' => 0, 'sprawdzone' => 0]);

        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'auto_increment' => true],
            'ip'            => ['type' => 'INET'],
            'ptr'           => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'forward_ip'    => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'status'        => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'blad'],
            'problem_opis'  => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'incydent_id'   => ['type' => 'BIGINT', 'null' => true],
            'sprawdzone_at' => ['type' => 'TIMESTAMPTZ'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['ip']);
        $this->forge->addKey('status');
        $this->forge->createTable('mcs_ptr_ip', true);

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'started_at' => ['type' => 'TIMESTAMPTZ'],
            'zakonczono' => ['type' => 'TIMESTAMPTZ', 'null' => true],
            'status'     => ['type' => 'VARCHAR', 'constraint' => 16],
            'sprawdzone' => ['type' => 'INT', 'default' => 0],
            'problemy'   => ['type' => 'INT', 'default' => 0],
            'blad'       => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('started_at');
        $this->forge->createTable('mcs_ptr_historia', true);
    }

    public function down()
    {
        $this->forge->dropTable('mcs_ptr_historia', true);
        $this->forge->dropTable('mcs_ptr_ip', true);
        $this->forge->dropTable('mcs_ptr_stan', true);
    }
}
