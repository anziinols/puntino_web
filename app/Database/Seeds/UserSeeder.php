<?php

namespace App\Database\Seeds;

use App\Models\UserModel;
use CodeIgniter\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run()
    {
        $model = new UserModel();

        // Idempotent: safe to run more than once
        if ($model->withDeleted()->where('username', 'ngande')->first() !== null) {
            return;
        }

        $model->insert([
            'username'      => 'ngande',
            'password_hash' => password_hash('dakoii', PASSWORD_DEFAULT),
            'name'          => 'Ngande',
            'is_active'     => 1,
        ]);
    }
}
