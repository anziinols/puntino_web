<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** Checklist scorings of races (ChecklistService): one row per race and checklist version. */
class ChecklistScoreModel extends Model
{
    use HasUlid;

    protected $table         = 'checklist_scores';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'source', 'race_id', 'race_title', 'meeting', 'discipline', 'race_start', 'version_id', 'facts',
        'applied', 'scores', 'totals', 'market', 'positions', 'after_start', 'model', 'tokens', 'cost', 'created_by'];
    protected $useTimestamps = true;

    /** The race's scoring under exactly this version, or null. */
    public function findOne(string $source, string $raceId, string $versionId): ?array
    {
        return $this->where(['source' => $source, 'race_id' => $raceId, 'version_id' => $versionId])->first();
    }

    /** The race's scoring under this version, or else its newest scoring under any version. */
    public function forRace(string $source, string $raceId, ?string $versionId): ?array
    {
        if ($versionId !== null) {
            $row = $this->where(['source' => $source, 'race_id' => $raceId, 'version_id' => $versionId])->first();
            if ($row !== null) {
                return $row;
            }
        }

        return $this->where(['source' => $source, 'race_id' => $raceId])->orderBy('id', 'DESC')->first();
    }

    /** Scorings whose result is not known yet, of races that started at least $minutes ago (oldest first). */
    public function awaitingResult(int $minutes, int $limit): array
    {
        return $this->where('positions', null)
            ->where('race_start <', gmdate('Y-m-d H:i:s', time() - $minutes * 60))
            ->orderBy('race_start', 'ASC')
            ->findAll($limit);
    }

    /** Scorings with a known result, newest first. */
    public function resulted(int $limit): array
    {
        return $this->where('positions IS NOT NULL')->where('positions !=', '{}')->orderBy('race_start', 'DESC')->findAll($limit);
    }
}
