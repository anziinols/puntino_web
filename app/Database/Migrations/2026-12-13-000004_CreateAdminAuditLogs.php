<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Append-only audit trail for admin system actions: migrations, backups,
 * AI settings and self-updates.
 */
class CreateAdminAuditLogs extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 26],
            'user_id'    => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],
            'action'     => ['type' => 'VARCHAR', 'constraint' => 32],
            'subject'    => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'result'     => ['type' => 'VARCHAR', 'constraint' => 10],
            'message'    => ['type' => 'TEXT', 'null' => true],
            'ip_address' => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('action');
        $this->forge->addKey('created_at');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('admin_audit_logs');
    }

    public function down()
    {
        $this->forge->dropTable('admin_audit_logs');
    }
}
