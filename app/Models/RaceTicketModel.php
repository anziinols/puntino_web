<?php

namespace App\Models;

use App\Libraries\TicketStats;
use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * The saved tickets of the Tickets page (TicketService): one per race, the system's own, so the same for every user.
 * All times are UTC.
 */
class RaceTicketModel extends Model
{
    use HasUlid;

    protected $table         = 'race_tickets';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'race_id', 'race_date', 'race_start', 'meeting', 'race_title', 'discipline', 'field', 'odds_at',
        'quinella_strong', 'trifecta_strong', 'bankers', 'odds', 'tickets', 'status', 'result', 'dividends', 'check_at'];
    protected $useTimestamps = true;

    /** False until the migrations of the table have been run. */
    public function ready(): bool
    {
        return $this->db->tableExists($this->table) && $this->db->fieldExists('bankers', $this->table);
    }

    /**
     * Keeps what the page showed for a race: the first one given. Only one with a strong bet can replace it, while it has no
     * strong bet itself, or one with a banker, while it has neither. So the record of the strong bets is the same with or
     * without bankers: what the page said when it first called them strong, at the bar chosen there (quinella_strong and
     * trifecta_strong serve only here). Safe when two tabs give the same race at once.
     */
    public function keep(array $row): void
    {
        $now = date('Y-m-d H:i:s');
        $this->builder()->ignore(true)->insert(['id' => self::newUlid(), 'created_at' => $now, 'updated_at' => $now] + $row);

        $strong = $row['quinella_strong'] || $row['trifecta_strong'];
        if ($this->db->affectedRows() === 0 && ($strong || $row['bankers'])) {
            $this->builder()->where(['race_id' => $row['race_id'], 'status' => null, 'quinella_strong' => 0, 'trifecta_strong' => 0] + ($strong ? [] : ['bankers' => 0]))
                ->update(['updated_at' => $now] + $row);
        }
    }

    /** Tickets to look up in the feed now: the race should have run, or its dividends may have come in. Longest due first. */
    public function due(int $limit): array
    {
        return $this->where('check_at <=', date('Y-m-d H:i:s'))->orderBy('check_at', 'ASC')->findAll($limit);
    }

    public function countDue(): int
    {
        return $this->where('check_at <=', date('Y-m-d H:i:s'))->countAllResults();
    }

    /**
     * Saved tickets for the Results tab and the analysis page, whatever their status, newest race first, each with all that is
     * saved with a race now (TicketStats::complete()).
     *
     * @param array{discipline?: string, from?: string, to?: string} $f discipline = one letter for each type wanted ("TG"), '' = all
     */
    public function saved(array $f): array
    {
        $q = $this->select('id, race_id, race_date, race_start, meeting, race_title, discipline, field, odds, tickets, status, result, dividends');

        foreach (['from' => 'race_date >=', 'to' => 'race_date <='] as $key => $column) {
            if (($f[$key] ?? '') !== '') {
                $q->where($column, $f[$key]);
            }
        }
        if (($f['discipline'] ?? '') !== '') {
            $q->whereIn('discipline', str_split($f['discipline']));
        }

        return array_map(TicketStats::complete(...), $q->orderBy('race_start', 'DESC')->orderBy('id', 'DESC')->findAll());
    }
}
