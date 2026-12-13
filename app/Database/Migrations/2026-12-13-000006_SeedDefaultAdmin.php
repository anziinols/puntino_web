<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Config\Database;

/**
 * Runs UserSeeder as part of `php spark migrate`, so a fresh install (or the
 * Migrations page, or a self-update) always ends up with the default admin
 * account without a separate `php spark db:seed` step.
 *
 * UserSeeder is idempotent: it creates the admin when missing and otherwise only
 * makes sure the account keeps the admin role. It runs after the users table has
 * its final shape (ULID ids, role column).
 */
class SeedDefaultAdmin extends Migration
{
    public function up()
    {
        Database::seeder($this->DBGroup)->call('UserSeeder');
    }

    public function down()
    {
        // Accounts are kept: rolling back this step must not delete users.
    }
}
