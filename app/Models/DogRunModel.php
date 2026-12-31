<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * The runs of the UK greyhounds (DogHistory): one row for every dog in every race. Dogs and tracks go by their names in small
 * letters only. Once added a row is never changed.
 */
class DogRunModel extends Model
{
    use HasUlid;

    protected $table         = 'dog_runs';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'race_id', 'race_date', 'track', 'distance', 'trap', 'dog', 'position', 'odds', 'said', 'split', 'run', 'adjusted', 'speed', 'style'];

    /** The last day with a run; null = there is none, or the migration of the table has not been run. */
    public function lastDay(): ?string
    {
        return $this->db->tableExists($this->table) ? $this->builder()->selectMax('race_date')->get()->getRowArray()['race_date'] : null;
    }

    /** The first day with a run after this one; null = there is none. */
    public function dayAfter(string $day): ?string
    {
        return $this->builder()->selectMin('race_date')->where('race_date >', $day)->get()->getRowArray()['race_date'];
    }

    /** All runs of a day. */
    public function ofDay(string $day): array
    {
        return $this->builder()->where('race_date', $day)->orderBy('race_id')->orderBy('trap')->get()->getResultArray();
    }

    /** Adds runs, all of them or none. One that is already here stays as it is. */
    public function add(array $runs): void
    {
        $this->db->transException(true)->transStart();
        foreach (array_chunk($runs, 500) as $some) {
            $this->builder()->ignore(true)->insertBatch(array_map(static fn (array $run) => ['id' => self::newUlid()] + $run, $some));
        }
        $this->db->transComplete();
    }

    /**
     * What these dogs did before a day.
     *
     * @return array<string, list<array{race_date: string, position: string, speed: ?string, style: ?string}>> by dog, its last run first
     */
    public function before(array $dogs, string $date): array
    {
        $runs = [];
        if ($dogs !== []) {
            $rows = $this->builder()->select('dog, race_date, position, speed, style')->whereIn('dog', $dogs)->where('race_date <', $date)
                ->orderBy('race_date', 'DESC')->orderBy('race_id', 'DESC')->get()->getResultArray();
            foreach ($rows as $row) {
                $runs[$row['dog']][] = $row;
            }
        }

        return $runs;
    }

    /**
     * What the traps of a course did before a day: how many dogs ran from each, and how many more of them finished in the first
     * three than their odds said.
     *
     * @return array<int, array{runs: int, more: float}> by trap
     */
    public function traps(string $track, int $distance, string $date): array
    {
        $rows = $this->builder()->select('trap, COUNT(*) AS runs, SUM(CASE WHEN position <= 3 THEN 1 ELSE 0 END) - SUM(said) AS more', false)
            ->where(['track' => $track, 'distance' => $distance, 'race_date <' => $date, 'said >' => 0])->groupBy('trap')->get()->getResultArray();

        return array_map(static fn (array $r) => ['runs' => (int) $r['runs'], 'more' => (float) $r['more']], array_column($rows, null, 'trap'));
    }

    /**
     * The times run on a course from one day up to another, that one not included; fastest first.
     *
     * @param string $time 'split' or 'adjusted'
     *
     * @return list<string>
     */
    public function times(string $time, string $track, int $distance, string $from, string $before): array
    {
        return array_column($this->builder()->select($time)->where(['track' => $track, 'distance' => $distance, 'race_date >=' => $from, 'race_date <' => $before, "{$time} >" => 0])
            ->orderBy($time)->get()->getResultArray(), $time);
    }
}
