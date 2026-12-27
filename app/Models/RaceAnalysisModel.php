<?php

namespace App\Models;

use App\Libraries\FieldChanges;
use App\Libraries\HitRule;
use App\Libraries\RaceAnalysisService;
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
    protected $allowedFields = ['id', 'user_id', 'source', 'race_id', 'race_date', 'race_title', 'discipline', 'meeting', 'model',
        'guideline_id', 'case_ids', 'analysis', 'tokens', 'cost', 'generated_at', 'pre_race', 'minutes_to_jump', 'outcome', 'settled_at', 'checked_at',
        'review', 'review_model', 'review_tokens', 'review_cost', 'reviewed_at', 'review_attempts'];
    protected $useTimestamps = true;

    /** How long to wait before asking the feed again about a race that had no result yet. */
    public const RECHECK_MINUTES = 10;

    /** A stored result with fewer than three placed runners (the feed had only the winner at the time), and its opposite. */
    private const PLACES_MISSING = "outcome NOT LIKE '%\"pos\":%\"pos\":%\"pos\":%'";
    private const PLACES_KNOWN   = "outcome LIKE '%\"pos\":%\"pos\":%\"pos\":%'";

    /** Missing placings are looked for until this many days after the race. */
    private const PLACES_DAYS = 14;

    /**
     * The user's saved analyses still waiting for a result that are due a check: race day has
     * come (in the meeting's time zone), and the race was not checked in the last few minutes. Oldest race first.
     */
    public function pendingFor(string $userId, int $limit = 0): array
    {
        return $this->pendingQuery($userId)->orderBy('race_date', 'ASC')->findAll($limit);
    }

    public function countPendingFor(string $userId): int
    {
        return $this->pendingQuery($userId)->countAllResults();
    }

    /**
     * The user's unsettled analyses of these races, however recently they were checked (the dashboard asks only about
     * races the feed already shows as final).
     *
     * @param list<string> $raceIds
     */
    public function unsettledRaces(string $userId, array $raceIds): array
    {
        return $raceIds === [] ? [] : $this->where(['user_id' => $userId, 'source' => 'ladbrokes', 'settled_at' => null])
            ->whereIn('race_id', $raceIds)->findAll();
    }

    /** Same as pendingFor(), for every user (the automatic review run settles races before reviewing them). */
    public function pendingAll(int $limit = 0): array
    {
        return $this->pendingQuery(null)->orderBy('race_date', 'ASC')->findAll($limit);
    }

    private function pendingQuery(?string $userId): self
    {
        if ($userId !== null) {
            $this->where('user_id', $userId);
        }

        // race_date is the meeting's local date (Australia/NZ run up to 13 hours ahead of the server's UTC),
        // so allow one day ahead: a race that has not run yet is just checked again later
        return $this->groupStart()
                ->where('settled_at', null)
                ->orGroupStart() // stored when only the winner was known: the other places are fetched later
                    ->like('outcome', '"status":"resulted"')
                    ->where(self::PLACES_MISSING, null, false)
                    ->where('race_date >=', date('Y-m-d', strtotime('-' . self::PLACES_DAYS . ' days')))
                ->groupEnd()
            ->groupEnd()
            ->where('race_date <=', date('Y-m-d', strtotime('+1 day')))
            ->groupStart()
                ->where('checked_at', null)
                ->orWhere('checked_at <', date('Y-m-d H:i:s', time() - self::RECHECK_MINUTES * 60))
            ->groupEnd();
    }

    /**
     * Settled analyses for the Analysis page, newest race first.
     *
     * @param array{from?: string, to?: string, source?: string, discipline?: string, model?: string} $f
     */
    public function settledFor(string $userId, array $f = []): array
    {
        $q = $this->select('id, source, race_id, race_date, race_title, discipline, meeting, model, case_ids, analysis, pre_race, minutes_to_jump, outcome, review')
            ->where('user_id', $userId)
            ->where('settled_at IS NOT NULL');

        foreach (['from' => 'race_date >=', 'to' => 'race_date <=', 'source' => 'source', 'discipline' => 'discipline', 'model' => 'model'] as $key => $column) {
            if (($f[$key] ?? '') !== '') {
                $q->where($column, $f[$key]);
            }
        }

        return $q->orderBy('race_date', 'DESC')->orderBy('generated_at', 'DESC')->findAll();
    }

    /** Settled analyses with a pre-race snapshot that PatternStats cannot use yet: the runners' measured points are missing. */
    public function unmeasured(): array
    {
        return $this->select('id, race_id, race_date, pre_race')->where('source', 'ladbrokes')->where('settled_at IS NOT NULL')
            ->like('outcome', '"status":"resulted"')->where('pre_race IS NOT NULL')->notLike('pre_race', '"measured":true')
            ->orderBy('race_date', 'ASC')->findAll(); // oldest first: the feed drops old races
    }

    /** @return list<string> AI models the user has saved analyses from */
    public function modelsFor(string $userId): array
    {
        $rows = $this->select('model')->distinct()->where('user_id', $userId)->orderBy('model')->findAll();

        return array_column($rows, 'model');
    }

    public function findFor(string $userId, string $source, string $raceId): ?array
    {
        return $this->where(['user_id' => $userId, 'source' => $source, 'race_id' => $raceId])->first();
    }

    /**
     * The user's saved analyses for the Analysis chat's race picker, newest race first.
     * $search matches the race title or meeting.
     */
    public function chatRaces(string $userId, string $search = '', int $limit = 30): array
    {
        $q = $this->select('id, race_title, meeting, race_date, discipline, model, settled_at, reviewed_at')
            ->where('user_id', $userId);

        if ($search !== '') {
            $q->groupStart()->like('race_title', $search)->orLike('meeting', $search)->groupEnd();
        }

        return $q->orderBy('race_date', 'DESC')->orderBy('generated_at', 'DESC')->findAll($limit);
    }

    /**
     * The user's saved analyses for the chat's search tool, newest race first.
     * $f: search (race or meeting), from, to (race dates), discipline (T/G/H), model, status (upcoming|resulted|reviewed).
     */
    public function chatSearch(string $userId, array $f, int $limit = 500): array
    {
        $q = $this->select('id, race_title, meeting, race_date, discipline, model, analysis, outcome, settled_at, reviewed_at')
            ->where('user_id', $userId);

        if (($f['search'] ?? '') !== '') {
            $q->groupStart()->like('race_title', $f['search'])->orLike('meeting', $f['search'])->groupEnd();
        }
        foreach (['from' => 'race_date >=', 'to' => 'race_date <=', 'discipline' => 'discipline', 'model' => 'model'] as $key => $column) {
            if (($f[$key] ?? '') !== '') {
                $q->where($column, $f[$key]);
            }
        }
        match ($f['status'] ?? '') {
            'upcoming' => $q->where('settled_at IS NULL'),
            'resulted' => $q->where('settled_at IS NOT NULL'),
            'reviewed' => $q->where('reviewed_at IS NOT NULL'),
            default    => null,
        };

        return $q->orderBy('race_date', 'DESC')->orderBy('generated_at', 'DESC')->findAll($limit);
    }

    /** Statuses the Saved races page filters by. */
    public const SAVED_STATUSES = [
        'waiting'   => 'Waiting for a result',
        'resulted'  => 'Resulted',
        'reviewed'  => 'Reviewed',
        'no_result' => 'Abandoned or no result',
    ];

    /**
     * The user's saved analyses for the Saved races page, every status, newest race first.
     * $f: search (race or meeting), status (SAVED_STATUSES key), discipline (T/G/H), model, from, to (race dates).
     */
    public function savedList(string $userId, array $f, int $limit, int $offset = 0): array
    {
        return $this->savedQuery($userId, $f)
            ->select('id, source, race_id, race_date, race_title, discipline, meeting, model, analysis, outcome, generated_at, settled_at, reviewed_at')
            ->orderBy('race_date', 'DESC')->orderBy('generated_at', 'DESC')
            ->findAll($limit, $offset);
    }

    public function savedCount(string $userId, array $f): int
    {
        return $this->savedQuery($userId, $f)->countAllResults();
    }

    /** Ids of the user's saved analyses matching $f (for "delete all matching"), at most $cap. */
    public function matchingIds(string $userId, array $f, int $cap): array
    {
        return array_column($this->savedQuery($userId, $f)->select('id')->findAll($cap), 'id');
    }

    private function savedQuery(string $userId, array $f): self
    {
        $q = $this->where('user_id', $userId);

        if (($f['search'] ?? '') !== '') {
            $q->groupStart()->like('race_title', $f['search'])->orLike('meeting', $f['search'])->groupEnd();
        }
        foreach (['from' => 'race_date >=', 'to' => 'race_date <=', 'discipline' => 'discipline', 'model' => 'model'] as $key => $column) {
            if (($f[$key] ?? '') !== '') {
                $q->where($column, $f[$key]);
            }
        }
        match ($f['status'] ?? '') {
            'waiting'   => $q->where('settled_at IS NULL'),
            'resulted'  => $q->where('settled_at IS NOT NULL')->like('outcome', '"status":"resulted"'),
            'reviewed'  => $q->where('reviewed_at IS NOT NULL'),
            'no_result' => $q->where('settled_at IS NOT NULL')->notLike('outcome', '"status":"resulted"'),
            default     => null,
        };

        return $q;
    }

    /**
     * Permanently deletes the user's own saved analyses (with their results and reviews): a hard delete, the rows
     * are gone. Ids that are not the user's are ignored.
     *
     * @param list<string> $ids
     *
     * @return list<array{id: string, race_title: string, race_date: string}> the rows that were deleted
     */
    public function deleteForUser(string $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->select('id, race_title, race_date')->where('user_id', $userId)->whereIn('id', $ids)->findAll();
        if ($rows !== []) {
            // Their race profiles go too (the foreign key cascades; deleted here as well in case it is missing)
            if ($this->db->tableExists('race_profiles')) {
                $this->db->table('race_profiles')->whereIn('race_analysis_id', array_column($rows, 'id'))->delete();
            }
            $this->builder()->where('user_id', $userId)->whereIn('id', array_column($rows, 'id'))->delete();
        }

        return $rows;
    }

    /**
     * The user's saved analyses made because the race had no odds, whose race has no result yet. Races that had odds
     * the user chose to leave out (odds_withheld) are not waiting for anything.
     */
    public function waitingForOdds(string $userId): array
    {
        return $this->select('id, user_id, source, race_id, race_date, race_title, discipline, meeting, generated_at, pre_race')
            ->where(['user_id' => $userId, 'source' => 'ladbrokes', 'settled_at' => null])
            ->where('race_date >=', date('Y-m-d', strtotime('-2 days')))
            ->like('pre_race', '"baseline":"ai"')
            ->notLike('analysis', '"odds_withheld":true')
            ->findAll();
    }

    /** One of the user's saved analyses by its id, or null when it is not theirs. */
    public function chatRace(string $userId, string $id): ?array
    {
        return $this->where(['user_id' => $userId, 'id' => $id])->first();
    }

    /**
     * Race ids the user has a saved analysis for, from one source, with a race date from two days before
     * $date (UTC) to a day after. The dashboard goes back 24 hours, and a meeting's own date can be a day behind UTC (Americas).
     *
     * @return list<string>
     */
    public function savedRaceIds(string $userId, string $source, string $date): array
    {
        return array_keys($this->savedRaces($userId, $source, $date));
    }

    /**
     * Which of these Ladbrokes races the user has a saved analysis for, whatever their date.
     *
     * @param list<string> $raceIds
     *
     * @return list<string>
     */
    public function savedAmong(string $userId, array $raceIds): array
    {
        return $raceIds === [] ? [] : array_column($this->select('race_id')
            ->where(['user_id' => $userId, 'source' => 'ladbrokes'])
            ->whereIn('race_id', $raceIds)
            ->findAll(), 'race_id');
    }

    /**
     * Same races as savedRaceIds(), by race id: whether the saved analysis has a post-race review, whether its race is
     * settled, whether it was analysed without odds, and its hit / miss score (null until settled, or when the race has no winner to score).
     *
     * @return array<string, array{reviewed: bool, settled: bool, noOdds: bool, score: ?array{hit: bool, winnerPick: int, top: int, missed: ?float, exotics: array}}>
     */
    public function savedRaces(string $userId, string $source, string $date): array
    {
        $day  = strtotime($date);
        $rows = $this->select('race_id, reviewed_at, settled_at, analysis, outcome')
            ->where(['user_id' => $userId, 'source' => $source])
            ->where('race_date >=', date('Y-m-d', strtotime('-2 days', $day)))
            ->where('race_date <=', date('Y-m-d', strtotime('+1 day', $day)))
            ->findAll();

        $races = [];
        foreach ($rows as $row) {
            $settled  = $row['settled_at'] !== null;
            $analysis = json_decode((string) $row['analysis'], true) ?: [];
            $races[(string) $row['race_id']] = [
                'reviewed' => $row['reviewed_at'] !== null,
                'settled'  => $settled,
                'noOdds'   => RaceAnalysisService::madeWithoutOdds($analysis),
                'score'    => $settled ? HitRule::fromOutcome($analysis, json_decode((string) $row['outcome'], true) ?: []) : null,
            ];
        }

        return $races;
    }

    /**
     * Reviewed analyses of all users, newest review first, for learning guidelines from.
     *
     * @return list<array{race_title: string, discipline: ?string, race_date: string, model: string, analysis: string, review: string, pre_race: ?string}>
     */
    public function reviewed(int $limit, ?string $from = null, bool $marketOnly = false): array
    {
        return $this->reviewedQuery($from, $marketOnly)
            ->select('id, race_title, discipline, race_date, model, guideline_id, case_ids, analysis, review, pre_race, outcome, reviewed_at')
            ->orderBy('reviewed_at', 'DESC')
            ->findAll($limit);
    }

    /**
     * Ids of every review reviewed() would match, without its limit, newest review first.
     *
     * @return list<string>
     */
    public function reviewedIds(?string $from = null, bool $marketOnly = false): array
    {
        return array_column($this->reviewedQuery($from, $marketOnly)->select('id')->orderBy('reviewed_at', 'DESC')->orderBy('id', 'DESC')->findAll(), 'id');
    }

    /**
     * reviewed() for a list of ids, in the same order; ones deleted since are left out.
     *
     * @param list<string> $ids
     */
    public function reviewedByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->reviewedQuery(null, false)
            ->select('id, race_title, discipline, race_date, model, guideline_id, case_ids, analysis, review, pre_race, outcome, reviewed_at')
            ->whereIn('id', $ids)->orderBy('reviewed_at', 'DESC')->orderBy('id', 'DESC')->findAll();
    }

    /** How many reviews reviewed() would read (before its limit). */
    public function countReviewed(?string $from = null, bool $marketOnly = false): int
    {
        return $this->reviewedQuery($from, $marketOnly)->countAllResults();
    }

    /**
     * Reviews written at or after $from (UTC, Y-m-d H:i:s), and with $marketOnly only of analyses
     * made on the market baseline, whose pre-race snapshot says so.
     */
    private function reviewedQuery(?string $from, bool $marketOnly): self
    {
        $q = $this->where('reviewed_at IS NOT NULL');

        if ($from !== null) {
            $q->where('reviewed_at >=', $from);
        }
        if ($marketOnly) {
            $q->like('pre_race', '"baseline":"market"');
        }

        return $q;
    }

    /**
     * Saved analyses of every user due an automatic review: the race resulted (settled), no review yet, from
     * the last $days days, and fewer than $maxAttempts failed tries. Oldest race first.
     */
    public function dueForReview(int $limit, int $days, int $maxAttempts): array
    {
        return $this->where('settled_at IS NOT NULL')
            ->where('reviewed_at', null)
            ->where('source', 'ladbrokes')
            ->like('outcome', '"status":"resulted"')
            ->where('review_attempts <', $maxAttempts)
            ->groupStart() // wait for the full placings, but not for ever
                ->where(self::PLACES_KNOWN, null, false)
                ->orWhere('race_date <', date('Y-m-d', strtotime('-1 day')))
            ->groupEnd()
            ->where('race_date >=', date('Y-m-d', strtotime('-' . max(0, $days) . ' days')))
            ->orderBy('race_date', 'ASC')
            ->orderBy('generated_at', 'ASC')
            ->findAll($limit);
    }

    /** Counts a failed automatic review, so dueForReview() gives up on the race after a few. */
    public function recordReviewFailure(string $id): void
    {
        $this->set('review_attempts', 'review_attempts + 1', false)->where('id', $id)->update();
    }

    /** When the first analysis on the market baseline was made (UTC), or null. */
    public function firstMarketAnalysis(): ?string
    {
        $row = $this->selectMin('generated_at', 'first')->like('pre_race', '"baseline":"market"')->first();

        return $row['first'] ?? null;
    }

    /**
     * Stores the post-race review on the saved analysis.
     *
     * @param array{review: array, model: string, tokens: int, cost: ?float} $result
     */
    public function saveReview(string $id, array $result): void
    {
        $this->update($id, [
            'review'        => json_encode($result['review'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'review_model'  => mb_substr($result['model'], 0, 120),
            'review_tokens' => $result['tokens'],
            'review_cost'   => $result['cost'],
            'reviewed_at'   => date('Y-m-d H:i:s'),
            'review_attempts' => 0,
        ]);
    }

    /** Adds the review trigger's categories of the recommendations (ReviewTriggerService) to a saved review. */
    public function saveThemes(string $id, array $themes): void
    {
        $row    = $this->select('review')->find($id);
        $review = json_decode((string) ($row['review'] ?? ''), true);

        if (is_array($review)) {
            $review['themes'] = $themes;
            $this->update($id, ['review' => json_encode($review, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
    }

    /**
     * Compares the race now with the field a saved analysis was made on, and records any scratchings since in the
     * analysis (FieldChanges). Writes only when something changed.
     *
     * @return array the analysis, with its scratchings up to date
     */
    public function recordFieldChanges(array $row, array $race): array
    {
        $analysis = json_decode((string) $row['analysis'], true) ?: [];
        $old      = $analysis[FieldChanges::KEY] ?? [];
        $log      = FieldChanges::log($old, FieldChanges::between(json_decode((string) ($row['pre_race'] ?? ''), true) ?: null, $race, $analysis));

        if ($log === $old) {
            return $analysis;
        }

        unset($analysis[FieldChanges::KEY]);
        if ($log !== []) {
            $analysis[FieldChanges::KEY] = $log;
        }

        // Only while it is still the same analysis: a re-run may have replaced it since the row was read
        $this->builder()->where(['id' => $row['id'], 'generated_at' => $row['generated_at']])
            ->update(['analysis' => json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return $analysis;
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
            // the guideline version attached to the prompt, to measure accuracy per version (null = none)
            'guideline_id' => $result['guidelineId'] ?? null,
            // the reviewed past races shown to it as case notes (PastCases), to compare with and without them (null = none)
            'case_ids'     => ! empty($result['caseIds']) ? json_encode(array_values($result['caseIds'])) : null,
            'analysis'     => json_encode($result['analysis'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'tokens'       => $result['tokens'],
            'cost'         => $result['cost'],
            'generated_at' => date('Y-m-d H:i:s', strtotime($result['generatedAt'])),
            // the odds and chances the analysis was made on (absent from analyses cached before it existed)
            'pre_race'        => isset($result['preRace']) ? json_encode($result['preRace'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'minutes_to_jump' => $result['preRace']['minutes_to_jump'] ?? null,
            // a review belongs to the analysis it reviewed: a new analysis starts without one
            'review'        => null,
            'review_model'  => null,
            'review_tokens' => 0,
            'review_cost'   => null,
            'reviewed_at'   => null,
            'review_attempts' => 0,
        ];

        // known before the race, so unsettled analyses can be grouped too (settling fills them otherwise)
        foreach (['discipline' => 1, 'meeting' => 120] as $key => $len) {
            if (($result[$key] ?? '') !== '') {
                $row[$key] = mb_substr($result[$key], 0, $len);
            }
        }

        $existing = $this->findFor($userId, $source, $raceId);

        // Scratchings noted on the analysis this replaces stay on record: as they were when it is the same analysis
        // saved again, or as taken into account when it is a re-run
        if ($existing) {
            $old = json_decode((string) $existing['analysis'], true) ?: [];
            $log = $existing['generated_at'] === $row['generated_at']
                ? ($old[FieldChanges::KEY] ?? [])
                : FieldChanges::carryOver($old, json_decode((string) $existing['pre_race'], true) ?: null, $result['preRace'] ?? null);
            if ($log !== []) {
                $row['analysis'] = json_encode([FieldChanges::KEY => $log] + $result['analysis'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $existing ? $this->update($existing['id'], $row) : $this->insert($row);

        if ($existing && $existing['generated_at'] !== $row['generated_at']) {
            try {
                (new NotificationModel())->markReadForAnalysis($existing['id']);
            } catch (\Throwable $e) { // the analysis is saved: a notification left unread is no reason to fail
                log_message('warning', 'Notifications not updated: {msg}', ['msg' => $e->getMessage()]);
            }
        }
    }
}
