<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * The saved tickets of Racing → Tickets (TicketService): one per race, the system's own, so the same for every user.
 * All times are UTC.
 */
class RaceTicketModel extends Model
{
    use HasUlid;

    protected $table         = 'race_tickets';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'race_id', 'race_date', 'race_start', 'meeting', 'race_title', 'discipline', 'field', 'odds_at',
        'quinella_strong', 'trifecta_strong', 'odds', 'tickets', 'status', 'result', 'dividends', 'check_at'];
    protected $useTimestamps = true;

    /** False until the migration that makes the table has been run. */
    public function ready(): bool
    {
        return $this->db->tableExists($this->table);
    }

    /**
     * Keeps a race's ticket: the first one given, which only a strong one can replace while it is not strong itself. So
     * the record holds what the page said when it first said Ready. Safe when two tabs give the same race at once.
     */
    public function keep(array $row): void
    {
        $now = date('Y-m-d H:i:s');
        $this->builder()->ignore(true)->insert(['id' => self::newUlid(), 'created_at' => $now, 'updated_at' => $now] + $row);

        if ($this->db->affectedRows() === 0 && ($row['quinella_strong'] || $row['trifecta_strong'])) {
            $this->builder()->where(['race_id' => $row['race_id'], 'status' => null, 'quinella_strong' => 0, 'trifecta_strong' => 0])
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
     * Saved tickets for the results page, whatever their status, newest race first.
     *
     * @param array{races?: string, discipline?: string, from?: string, to?: string} $f races 'strong' = only races with a strong bet
     */
    public function saved(array $f): array
    {
        $q = $this->select('id, race_id, race_date, race_start, meeting, race_title, discipline, field, quinella_strong, trifecta_strong, tickets, status, result, dividends');

        if (($f['races'] ?? '') === 'strong') {
            $q->groupStart()->where('quinella_strong', 1)->orWhere('trifecta_strong', 1)->groupEnd();
        }
        foreach (['from' => 'race_date >=', 'to' => 'race_date <=', 'discipline' => 'discipline'] as $key => $column) {
            if (($f[$key] ?? '') !== '') {
                $q->where($column, $f[$key]);
            }
        }

        return $q->orderBy('race_start', 'DESC')->orderBy('id', 'DESC')->findAll();
    }
}
