<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** What each device was already told about a race: a banker, a strong quinella, a strong trifecta. Kept for two days. */
class TicketAlertModel extends Model
{
    use HasUlid;

    protected $table         = 'ticket_alerts';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'subscription_id', 'race_id', 'kind'];
    protected $useTimestamps = true;
    protected $updatedField  = '';

    /**
     * Marks these as told, and returns the ones that were not yet. Safe when an open page and the background check read the
     * same race at once: only one of them gets each.
     *
     * @param list<string> $kinds
     *
     * @return list<string>
     */
    public function claim(string $subscriptionId, string $raceId, array $kinds): array
    {
        return array_values(array_filter($kinds, function ($kind) use ($subscriptionId, $raceId) {
            $this->builder()->ignore(true)->insert(['id' => self::newUlid(), 'subscription_id' => $subscriptionId, 'race_id' => $raceId,
                'kind' => $kind, 'created_at' => date('Y-m-d H:i:s')]);

            return $this->db->affectedRows() > 0;
        }));
    }

    /** Takes a claim back when the message did not get through, so it is tried again. */
    public function release(string $subscriptionId, string $raceId, array $kinds): void
    {
        $this->where(['subscription_id' => $subscriptionId, 'race_id' => $raceId])->whereIn('kind', $kinds)->delete();
    }

    public function forgetOld(): void
    {
        $this->where('created_at <', date('Y-m-d H:i:s', time() - 2 * DAY))->delete();
    }
}
