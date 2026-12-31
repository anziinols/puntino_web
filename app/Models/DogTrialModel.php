<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** What our own 3 and the first 3 by the odds did in every UK greyhound race of the trial (DogTrial): one row per race. */
class DogTrialModel extends Model
{
    use HasUlid;

    protected $table         = 'dog_trial';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'race_id', 'race_date', 'odds_placed', 'own_placed', 'changed', 'surer'];

    /** False until the migration of the table has been run. */
    public function ready(): bool
    {
        return $this->db->tableExists($this->table);
    }

    /** The last day that was judged; null = none yet. */
    public function lastDay(): ?string
    {
        return $this->builder()->selectMax('race_date')->get()->getRowArray()['race_date'];
    }

    /** Adds races. One that is already here stays as it is. */
    public function add(array $races): void
    {
        if ($races !== []) {
            $this->builder()->ignore(true)->insertBatch(array_map(static fn (array $race) => ['id' => self::newUlid()] + $race, $races));
        }
    }

    /**
     * The races of a period, added up.
     *
     * @param string $from first day, $to last day; '' = no limit
     *
     * @return list<array<string, string>> a row for the races where the two threes are the same, and one for those where they differ
     */
    public function sums(string $from, string $to): array
    {
        $q = $this->builder()->select('changed, COUNT(*) AS races, SUM(CASE WHEN odds_placed = 3 THEN 1 ELSE 0 END) AS odds_hits, SUM(odds_placed) AS odds_placed,
            SUM(CASE WHEN own_placed = 3 THEN 1 ELSE 0 END) AS own_hits, SUM(own_placed) AS own_placed, SUM(surer) AS surer, SUM(surer * surer) AS spread', false);
        foreach (['race_date >=' => $from, 'race_date <=' => $to] as $limit => $day) {
            if ($day !== '') {
                $q->where($limit, $day);
            }
        }

        return $q->groupBy('changed')->get()->getResultArray();
    }
}
