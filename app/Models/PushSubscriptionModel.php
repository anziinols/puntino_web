<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** The phones and computers that asked for the notifications of the Tickets page, each with the choices made on it. */
class PushSubscriptionModel extends Model
{
    use HasUlid;

    protected $table         = 'push_subscriptions';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'user_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'bar', 'bets', 'types'];
    protected $useTimestamps = true;

    /** False until the migration of the table has been run. */
    public function ready(): bool
    {
        return $this->db->tableExists($this->table);
    }

    /** Adds a device, or updates its choices. A device belongs to the user who last turned the notifications on there. */
    public function keep(array $row): void
    {
        $row['endpoint_hash'] = hash('sha256', $row['endpoint']);
        $known                = $this->where('endpoint_hash', $row['endpoint_hash'])->first();
        $known === null ? $this->insert($row) : $this->update($known['id'], $row);
    }

    public function ofUser(string $userId, string $endpoint): ?array
    {
        return $this->where(['user_id' => $userId, 'endpoint_hash' => hash('sha256', $endpoint)])->first();
    }

    /** The devices to tell about a race of this type (T, G or H): only those of users who may still sign in. */
    public function forType(string $type): array
    {
        return $type === '' ? [] : $this->select('push_subscriptions.*')->join('users', 'users.id = push_subscriptions.user_id')
            ->where(['users.is_active' => 1, 'users.deleted_at' => null])->like('types', $type)->findAll();
    }
}
