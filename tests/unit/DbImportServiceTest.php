<?php

use App\Libraries\DbImportService;
use App\Libraries\SqlDumpReader;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal On an in-memory database, with files made here. Table names have the db_ prefix of the test connection. */
final class DbImportServiceTest extends CIUnitTestCase
{
    private const TABLES = "DROP TABLE IF EXISTS `db_users`;\nCREATE TABLE `db_users` (\n  `username` varchar(50) NOT NULL,\n  `id` char(26) NOT NULL,\n  PRIMARY KEY (`id`)\n);\n";

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'sql');
        $id         = ['type' => 'CHAR', 'constraint' => 26];
        $forge      = Config\Database::forge();

        $forge->addField(['id' => $id, 'username' => ['type' => 'VARCHAR', 'constraint' => 50]]);
        $forge->addPrimaryKey('id')->addUniqueKey('username')->createTable('users');
        $forge->addField(['id' => $id, 'user_id' => $id + ['null' => true], 'message' => ['type' => 'TEXT', 'null' => true]]);
        $forge->addPrimaryKey('id')->addForeignKey('user_id', 'users', 'id')->createTable('admin_audit_logs');
        $forge->addField(['id' => $id, 'user_id' => $id, 'race' => ['type' => 'INT']]);
        $forge->addPrimaryKey('id')->addUniqueKey(['user_id', 'race'])->addForeignKey('user_id', 'users', 'id')->createTable('picks');
        $forge->addField(['id' => ['type' => 'INT'], 'version' => ['type' => 'VARCHAR', 'constraint' => 50]]);
        $forge->addPrimaryKey('id')->createTable('ticket_alerts');

        db_connect()->table('users')->insert(['id' => 'HERE', 'username' => 'admin']);
        db_connect()->table('picks')->insert(['id' => 'P0', 'user_id' => 'HERE', 'race' => 7]);
    }

    protected function tearDown(): void
    {
        foreach (['picks', 'admin_audit_logs', 'users', 'ticket_alerts'] as $table) {
            Config\Database::forge()->dropTable($table);
        }
        unlink($this->file);
        parent::tearDown();
    }

    public function testAddsOnlyWhatIsMissingAndRunsNothing(): void
    {
        $sql = "\xEF\xBB\xBF-- it's a dump; with a comment\n/*!40101 SET NAMES utf8mb4 */;\n"
            . "INSERT INTO `db_admin_audit_logs` (`id`, `user_id`, `message`, `gone`) VALUES\n('A1','THERE','by the admin',1),\n('A2','NEW',NULL,1),('A3','NOBODY','x',1);\n"
            . "INSERT INTO `db_picks` (`id`,`user_id`,`race`) VALUES ('P1','THERE',7),('P2','THERE',8),('P3','NOBODY',9);\n"
            . "INSERT INTO `db_migrations` (`id`,`version`) VALUES (99,'x');\nINSERT INTO `db_ticket_alerts` (`id`,`version`) VALUES (99,'x');\nINSERT INTO `old_table` VALUES (1);\n"
            . self::TABLES . "INSERT INTO `db_users` VALUES ('admin','THERE'),('maria','NEW');\nDELETE FROM `db_users`;\n";

        $result = $this->import($sql);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(['HERE' => 'admin', 'NEW' => 'maria'], array_column($this->all('users'), 'username', 'id'));

        // The admin of the file is the admin here, under another id: the rows follow. An unknown user: no user, or no row.
        $this->assertSame(['A1' => 'HERE', 'A2' => 'NEW', 'A3' => null], array_column($this->all('admin_audit_logs'), 'user_id', 'id'));
        $this->assertSame(['P0' => 'HERE', 'P2' => 'HERE'], array_column($this->all('picks'), 'user_id', 'id'));
        $this->assertSame([], $this->all('ticket_alerts'));

        foreach (['5 new row(s)', 'skipped: 2.', 'missing: 1.', 'left out: old_table.', 'db_admin_audit_logs.gone'] as $part) {
            $this->assertStringContainsString($part, $result['message']);
        }

        $again = $this->import($sql);
        $this->assertStringStartsWith('Nothing new in the file.', $again['message']);
        $this->assertCount(3, $this->all('admin_audit_logs'));
    }

    public function testAnErrorLeavesNothingBehind(): void
    {
        $users = self::TABLES . "INSERT INTO `db_users` VALUES ('maria','NEW')";

        foreach ([
            "{$users},('cut","{$users},('cut','X'", "{$users},('one value');", "{$users},(NOW(),'X');", "{$users};INSERT INTO db_users SELECT * FROM x;",
            "USE `a`; {$users}; USE `b`;", '-- empty', 'INSERT INTO other (id) VALUES (1);', "INSERT INTO db_users VALUES ('maria','NEW');",
        ] as $sql) {
            $result = $this->import($sql);
            $this->assertFalse($result['success'], $sql);
            $this->assertStringStartsWith('Nothing was imported.', $result['message']);
            $this->assertCount(1, $this->all('users'), $sql);
        }

        $this->assertTrue($this->import($users . ';')['success']); // and the next import works
        $this->assertCount(2, $this->all('users'));
    }

    public function testReadsValuesAsMySqlDoes(): void
    {
        $long = str_repeat('{"a":"it\'s;"}' . "\n", 60000); // longer than what is read at a time
        $sql  = "DELIMITER ;;\nCREATE PROCEDURE p() BEGIN INSERT INTO t (a) VALUES ('no'); END ;;\nDELIMITER ;\n"
            . "INSERT IGNORE INTO `db`.`t` (`a`, b) VALUES ('" . addslashes($long) . "', -1.50), ('it''s \\\\ \\Z\\0 \\% /* -- # */ `;', NULL),\n(_binary 'x', 0x4142), (\"say \"\"hi\"\" ''\", b'101') ON DUPLICATE KEY UPDATE a = 1;";
        file_put_contents($this->file, $sql);

        $rows = [];
        foreach ((new SqlDumpReader($this->file))->rows(static fn (string $table) => $table === 't') as [, $row]) {
            $rows[] = array_values($row);
        }

        $this->assertSame([[$long, '-1.50'], ["it's \\ \x1A\0 \\% /* -- # */ `;", null], ['x', 'AB'], ["say \"hi\" ''", '5']], $rows);
    }

    private function import(string $sql): array
    {
        file_put_contents($this->file, $sql);

        return (new DbImportService())->import($this->file);
    }

    private function all(string $table): array
    {
        return db_connect()->table($table)->orderBy('id')->get()->getResultArray();
    }
}
