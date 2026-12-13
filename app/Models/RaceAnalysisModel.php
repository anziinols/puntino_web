<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * Saved AI race analyses, one per user and race. `analysis` holds the cleaned
 * JSON from RaceAnalysisService (picks, value, roughie, bets, avoid, warnings).
 */
class RaceAnalysisModel extends Model
{
    use HasUlid;

    protected $table         = 'race_analyses';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'user_id', 'source', 'race_id', 'race_date', 'race_title', 'model',
        'analysis', 'tokens', 'cost', 'generated_at'];
    protected $useTimestamps = true;

    public function findFor(string $userId, string $source, string $raceId): ?array
    {
        return $this->where(['user_id' => $userId, 'source' => $source, 'race_id' => $raceId])->first();
    }

    /**
     * Race ids the user has a saved analysis for, from one source, with a race date within a day
     * of $date (the dashboard's local date can differ from the date the form guide saved under).
     *
     * @return list<string>
     */
    public function savedRaceIds(string $userId, string $source, string $date): array
    {
        $day  = strtotime($date);
        $rows = $this->select('race_id')
            ->where(['user_id' => $userId, 'source' => $source])
            ->where('race_date >=', date('Y-m-d', strtotime('-1 day', $day)))
            ->where('race_date <=', date('Y-m-d', strtotime('+1 day', $day)))
            ->findAll();

        return array_values(array_unique(array_map('strval', array_column($rows, 'race_id'))));
    }

    /**
     * Insert or replace the user's saved analysis for a race.
     *
     * @param array{analysis: array, model: string, tokens: int, cost: ?float, generatedAt: string, race: string} $result
     */
    public function saveFor(string $userId, string $source, string $raceId, string $date, array $result): void
    {
        $row = [
            'user_id'      => $userId,
            'source'       => $source,
            'race_id'      => $raceId,
            'race_date'    => $date,
            'race_title'   => mb_substr($result['race'], 0, 255),
            'model'        => mb_substr($result['model'], 0, 120),
            'analysis'     => json_encode($result['analysis'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'tokens'       => $result['tokens'],
            'cost'         => $result['cost'],
            'generated_at' => date('Y-m-d H:i:s', strtotime($result['generatedAt'])),
        ];

        $existing = $this->findFor($userId, $source, $raceId);
        $existing ? $this->update($existing['id'], $row) : $this->insert($row);
    }
}
