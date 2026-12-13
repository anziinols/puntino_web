<?php

namespace App\Database\Migrations;

use App\Models\UserModel;
use CodeIgniter\Database\Migration;

/**
 * Switch users.id from INT AUTO_INCREMENT to a CHAR(26) ULID, keeping existing rows.
 * Rebuilds the table (create users_new → copy rows with new ids → swap), which is
 * portable and needs no raw SQL. No other table references users.id yet.
 */
class ConvertUsersIdToUlid extends Migration
{
    public function up()
    {
        $this->rebuild(['type' => 'CHAR', 'constraint' => 26], static fn () => UserModel::newUlid());
    }

    public function down()
    {
        $this->rebuild(['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true], static fn () => null);
    }

    /**
     * @param array    $idField  column definition for the new id
     * @param callable $newId    returns the id for each copied row (null = let auto-increment assign)
     */
    private function rebuild(array $idField, callable $newId): void
    {
        $this->forge->dropTable('users_new', true); // leftover from an interrupted run

        $this->forge->addField([
            'id'            => $idField,
            'username'      => ['type' => 'VARCHAR', 'constraint' => 50],
            'password_hash' => ['type' => 'VARCHAR', 'constraint' => 255],
            'name'          => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'role'          => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'user'],
            'is_active'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'last_login_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at'    => ['type' => 'DATETIME', 'null' => true],
            'updated_at'    => ['type' => 'DATETIME', 'null' => true],
            'deleted_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('username', 'users_username');
        $this->forge->createTable('users_new');

        $this->db->transStart();
        // Oldest first, so ULIDs (time-ordered) follow the original creation order
        foreach ($this->db->table('users')->orderBy('created_at')->orderBy('id')->get()->getResultArray() as $row) {
            $id = $newId();
            if ($id === null) {
                unset($row['id']);
            } else {
                $row['id'] = $id;
                usleep(1000); // distinct millisecond per row keeps ULID order stable
            }
            $this->db->table('users_new')->insert($row);
        }
        $this->db->transComplete();

        $this->forge->dropTable('users');
        $this->forge->renameTable('users_new', 'users');
    }
}
