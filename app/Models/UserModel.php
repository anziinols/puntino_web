<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

class UserModel extends Model
{
    use HasUlid; // CHAR(26) ULID primary key

    public const ROLES = ['admin' => 'Admin', 'user' => 'User'];

    protected $table          = 'users';
    protected $primaryKey     = 'id';
    protected $returnType     = 'array';
    protected $useSoftDeletes = true;
    protected $allowedFields  = ['id', 'username', 'password_hash', 'name', 'role', 'is_active', 'last_login_at'];

    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $deletedField  = 'deleted_at';

    /**
     * Returns the active user matching the credentials, or null.
     */
    public function attemptLogin(string $username, string $password): ?array
    {
        $user = $this->where('username', $username)->where('is_active', 1)->first();

        if ($user === null || ! password_verify($password, $user['password_hash'])) {
            return null;
        }

        $this->update($user['id'], ['last_login_at' => date('Y-m-d H:i:s')]);

        return $user;
    }
}
