<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * genieacs_cve: WAN MAC urządzenia (do mapowania CPE bez external_ip → klient przez LMS macs/nodeid)
 * i IP rozwiązany przez LMS.
 */
class DodajWanMacMcsGenieacsCve extends Migration
{
    public function up()
    {
        $this->forge->addColumn('mcs_genieacs_cve_urzadzenia', [
            'wan_mac'     => ['type' => 'VARCHAR', 'constraint' => 17, 'null' => true],
            'resolved_ip' => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
        ]);
        $this->forge->addKey('wan_mac', false, false, 'mcs_genieacs_cve_urzadzenia_wan_mac_idx');
        $this->db->query('CREATE INDEX IF NOT EXISTS mcs_genieacs_cve_urzadzenia_wan_mac_idx ON mcs_genieacs_cve_urzadzenia (wan_mac)');
    }

    public function down()
    {
        $this->db->query('DROP INDEX IF EXISTS mcs_genieacs_cve_urzadzenia_wan_mac_idx');
        $this->forge->dropColumn('mcs_genieacs_cve_urzadzenia', ['wan_mac', 'resolved_ip']);
    }
}
