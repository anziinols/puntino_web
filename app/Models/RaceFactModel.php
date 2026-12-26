<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** The facts of a race before the jump (race_facts), for measuring the variables against the odds (VariableStats). */
class RaceFactModel extends Model
{
    use HasUlid;

    protected $table         = 'race_facts';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'source', 'race_id', 'race_date', 'discipline', 'facts'];
    protected $useTimestamps = true;

    /**
     * Keeps the facts of a race (RacingFeeds::ladbrokesRace()['race']). A later look before the jump replaces an earlier
     * one. $race must be as it was before the jump: the caller puts the odds back for a race that has run.
     */
    public function keep(string $source, string $raceId, string $date, array $race): void
    {
        $data = ['source' => $source, 'race_id' => $raceId, 'race_date' => $date, 'discipline' => (string) ($race['discipline'] ?? ''),
            'facts' => json_encode(self::trim($race), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        $id   = $this->where(['source' => $source, 'race_id' => $raceId])->select('id')->first()['id'] ?? null;
        $id === null ? $this->insert($data) : $this->update($id, $data);
    }

    /** Only what is known before the jump: never the finishing order, margins or dividends. */
    public static function trim(array $race): array
    {
        $out = array_intersect_key($race, array_flip(['title', 'meeting', 'discipline', 'start', 'distance', 'info']));
        foreach ($race['runners'] ?? [] as $r) {
            $r              = array_intersect_key($r, array_flip(['number', 'name', 'barrier', 'jockey', 'trainer', 'weight', 'age', 'sex', 'form', 'odds', 'scratched', 'details']));
            $r['details']   = array_values(array_filter($r['details'] ?? [], static fn ($d) => is_string($d) && ! str_starts_with($d, 'Owners:')));
            $out['runners'][] = $r;
        }

        return $out;
    }

    /** Analysed races with a result and pre-race odds whose facts are not kept yet, oldest first (the feed drops those first). */
    public function missing(): array
    {
        $rows = $this->db->query("SELECT a.race_id, a.source, a.race_date, a.pre_race FROM {$this->db->prefixTable('race_analyses')} a
            LEFT JOIN {$this->db->prefixTable('race_facts')} f ON f.source = a.source AND f.race_id = a.race_id
            WHERE f.id IS NULL AND a.source = 'ladbrokes' AND a.outcome LIKE '%\"status\":\"resulted\"%' AND a.pre_race LIKE '%\"odd\":%'
            ORDER BY a.race_date, a.generated_at")->getResultArray();

        return array_values(array_column($rows, null, 'race_id')); // analysed more than once: the latest prices
    }

    /**
     * Facts with their result, oldest race first: [race_id, race_date, discipline, facts, outcome].
     *
     * @return list<array>
     */
    public function settled(string $discipline = ''): array
    {
        $rows = $this->db->query("SELECT f.race_id, f.race_date, f.discipline, f.facts, a.outcome FROM {$this->db->prefixTable('race_facts')} f
            JOIN {$this->db->prefixTable('race_analyses')} a ON a.source = f.source AND a.race_id = f.race_id
            WHERE a.outcome LIKE '%\"status\":\"resulted\"%'" . ($discipline !== '' ? ' AND f.discipline = ' . $this->db->escape($discipline) : '') . '
            ORDER BY f.race_date, f.race_id')->getResultArray();

        return array_values(array_column($rows, null, 'race_id')); // the result is the same in every analysis of the race
    }
}
