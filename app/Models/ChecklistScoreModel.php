<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** Checklist scorings of races (ChecklistService): one row per run, so a race scored again keeps its earlier scorings. */
class ChecklistScoreModel extends Model
{
    use HasUlid;

    protected $table         = 'checklist_scores';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'source', 'race_id', 'race_title', 'meeting', 'discipline', 'race_start', 'version_id', 'facts',
        'applied', 'scores', 'totals', 'market', 'positions', 'after_start', 'model', 'tokens', 'cost', 'created_by'];
    protected $useTimestamps = true;

    /** Every scoring of a race, oldest first (run 1, run 2 …), with who ran it. */
    public function runs(string $source, string $raceId): array
    {
        return $this->select('checklist_scores.*, users.name AS created_by_name, users.username AS created_by_username')
            ->join('users', 'users.id = checklist_scores.created_by', 'left')
            ->where(['source' => $source, 'race_id' => $raceId])
            ->orderBy('checklist_scores.id', 'ASC')
            ->findAll();
    }

    /** Races scored, however many times each. */
    public function countRaces(): int
    {
        return (int) ($this->select('COUNT(DISTINCT race_id) AS n')->first()['n'] ?? 0);
    }

    /** Scored races whose result is not known yet and that started at least $minutes ago, each once (oldest first). */
    public function awaitingResult(int $minutes, int $limit): array
    {
        return $this->select('race_id, MIN(race_start) AS race_start')
            ->where('positions', null)
            ->where('race_start <', gmdate('Y-m-d H:i:s', time() - $minutes * 60))
            ->groupBy('race_id')
            ->orderBy('race_start', 'ASC')
            ->findAll($limit);
    }

    /** Stores the finishing positions (JSON) with every scoring of the race that has none yet. */
    public function saveResult(string $raceId, string $positions): void
    {
        $this->where('race_id', $raceId)->where('positions', null)->set(['positions' => $positions])->update();
    }

    /** Scorings with a known result, newest first. */
    public function resulted(int $limit): array
    {
        return $this->where('positions IS NOT NULL')->where('positions !=', '{}')->orderBy('race_start', 'DESC')->findAll($limit);
    }
}
