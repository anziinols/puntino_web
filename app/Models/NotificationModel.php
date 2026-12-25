<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** Notifications under the bell. ULIDs sort by time, so id order = age. All times are UTC. */
class NotificationModel extends Model
{
    use HasUlid;

    /** A race saved while it had no odds now has them (OddsNotifier). */
    public const ODDS_IN = 'odds_in';

    protected $table         = 'notifications';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'user_id', 'type', 'ref', 'race_analysis_id', 'title', 'body', 'url', 'expires_at', 'read_at'];
    protected $useTimestamps = true;

    /** The user's newest notifications of the last week. */
    public function recentFor(string $userId, int $limit = 20): array
    {
        return $this->where('user_id', $userId)->where('created_at >=', date('Y-m-d H:i:s', strtotime('-7 days')))
            ->orderBy('id', 'DESC')->findAll($limit);
    }

    /**
     * Adds a notification unless the user already has one for the same type and ref, also when two tabs check at once.
     *
     * @param array{user_id: string, type: string, ref: string, title: string} $row
     *
     * @return bool true when it is new
     */
    public function addOnce(array $row): bool
    {
        $now = date('Y-m-d H:i:s');
        $this->builder()->ignore(true)->insert(['id' => self::newUlid(), 'created_at' => $now, 'updated_at' => $now] + $row);

        return $this->db->affectedRows() > 0;
    }

    /** Marks one of the user's notifications read, or all of them when $id is null. */
    public function markRead(string $userId, ?string $id = null): void
    {
        $q = $this->builder()->where(['user_id' => $userId, 'read_at' => null]);
        if ($id !== null) {
            $q->where('id', $id);
        }
        $q->update(['read_at' => date('Y-m-d H:i:s')]);
    }

    /** The saved analysis was run again: what was notified about the earlier one is dealt with. */
    public function markReadForAnalysis(string $analysisId): void
    {
        $this->builder()->where(['race_analysis_id' => $analysisId, 'read_at' => null])->update(['read_at' => date('Y-m-d H:i:s')]);
    }
}
