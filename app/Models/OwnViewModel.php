<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** The AI's own view of a race, made without the odds (OwnViewService): one row per race, shared by all users. */
class OwnViewModel extends Model
{
    use HasUlid;

    protected $table         = 'own_views';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'race_id', 'race_title', 'meeting', 'discipline', 'race_start', 'summary', 'picks', 'chances', 'market',
        'scratched', 'positions', 'model', 'tokens', 'cost', 'created_by'];
    protected $useTimestamps = true;

    public function forRace(string $raceId): ?array
    {
        return $this->where('race_id', $raceId)->first();
    }

    /** Newest race first, optionally of one race type. */
    public function newest(string $discipline, int $limit): array
    {
        if ($discipline !== '') {
            $this->where('discipline', $discipline);
        }

        return $this->orderBy('race_start', 'DESC')->findAll($limit);
    }

    /** Races that started at least $minutes ago and have no result yet, oldest first. */
    public function awaitingResult(int $minutes, int $limit): array
    {
        return $this->select('id, race_id, race_start')
            ->where('positions', null)
            ->where('race_start <', gmdate('Y-m-d H:i:s', time() - $minutes * 60))
            ->orderBy('race_start', 'ASC')
            ->findAll($limit);
    }
}
