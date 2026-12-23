<?php

namespace App\Libraries;

use App\Models\RaceAnalysisModel;
use Throwable;

/**
 * Settles saved AI analyses for the Analysis page: once a race has run, its result and a
 * snapshot of the field (odds, barrier, form, jockey, ...) are stored on the saved row, so
 * the hit / miss stats are worked out from the database and never need the feed again. A result stored with only the
 * winner is checked again until the other places are in (RaceAnalysisModel::pendingQuery()).
 */
class RaceOutcomeService
{
    /** A race with no result this many days after race day is given up on (feed has nothing). */
    private const GIVE_UP_DAYS = 7;

    public function __construct(
        private ?RacingFeeds $feeds = null,
        private ?RaceAnalysisModel $analyses = null,
    ) {
        $this->feeds    ??= new RacingFeeds();
        $this->analyses ??= new RaceAnalysisModel();
    }

    /**
     * Check up to $limit of the user's pending analyses against the feed.
     *
     * @return array{checked: int, settled: int, remaining: int}
     */
    public function settlePending(string $userId, int $limit = 6): array
    {
        $checked = $settled = 0;

        foreach ($this->analyses->pendingFor($userId, $limit) as $row) {
            $checked++;
            $settled += $this->settle($row) ? 1 : 0;
        }

        return ['checked' => $checked, 'settled' => $settled, 'remaining' => $this->analyses->countPendingFor($userId)];
    }

    /**
     * Settle the user's saved analyses of the given races now.
     *
     * @param list<string> $raceIds
     *
     * @return array{checked: int, settled: int}
     */
    public function settleRaces(string $userId, array $raceIds): array
    {
        $checked = $settled = 0;

        foreach ($this->analyses->unsettledRaces($userId, $raceIds) as $row) {
            $checked++;
            $settled += $this->settle($row) ? 1 : 0;
        }

        return ['checked' => $checked, 'settled' => $settled];
    }

    /**
     * Same as settlePending(), across every user's pending analyses (spark reviews:auto).
     *
     * @return array{checked: int, settled: int}
     */
    public function settleAll(int $limit = 30): array
    {
        $checked = $settled = 0;

        foreach ($this->analyses->pendingAll($limit) as $row) {
            $checked++;
            $settled += $this->settle($row) ? 1 : 0;
        }

        return ['checked' => $checked, 'settled' => $settled];
    }

    /** True when the row now has a final outcome, or a fuller one than before. */
    private function settle(array $row): bool
    {
        $now    = date('Y-m-d H:i:s');
        $tooOld = strtotime($row['race_date']) < strtotime('-' . self::GIVE_UP_DAYS . ' days', strtotime(date('Y-m-d')));

        try {
            // Ladbrokes is the only feed: analyses from removed sources (PMU) can't be checked and are given up on
            $race = $row['source'] === 'ladbrokes' ? ($this->feeds->ladbrokesRace($row['race_id'])['race'] ?? []) : null;
        } catch (Throwable $e) {
            log_message('warning', 'Analysis: could not check race {src} {race}: {msg}', ['src' => $row['source'], 'race' => $row['race_id'], 'msg' => $e->getMessage()]);
            $race = null;
        }

        // Stored before all places were in: only a fuller result replaces it
        if (! empty($row['settled_at'])) {
            $new    = $this->snapshot('resulted', $race ?? []);
            $places = static fn (array $outcome): int => count(array_filter(array_column($outcome['runners'] ?? [], 'pos')));
            $fuller = ! empty($race['resulted']) && $places($new) > $places(json_decode((string) $row['outcome'], true) ?: []);
            $this->analyses->update($row['id'], ['checked_at' => $now]
                + ($fuller ? ['outcome' => json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] : []));

            return $fuller;
        }

        $abandoned = is_array($race) && preg_match('/abandon|annul/i', (string) ($race['status'] ?? ''));
        $resulted  = is_array($race) && ! empty($race['resulted']);

        if (! $resulted && ! $abandoned && ! $tooOld) {
            $this->analyses->update($row['id'], ['checked_at' => $now]); // not run yet: look again later

            return false;
        }

        $status = $resulted ? 'resulted' : ($abandoned ? 'abandoned' : 'unavailable');
        $update = ['outcome' => json_encode($this->snapshot($status, $race ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'settled_at' => $now, 'checked_at' => $now];

        if (! empty($race['discipline'])) {
            $update['discipline'] = $race['discipline'];
        }
        if (! empty($race['meeting'])) {
            $update['meeting'] = mb_substr($race['meeting'], 0, 120);
        }

        $this->analyses->update($row['id'], $update);

        return true;
    }

    /** What the stats need from the race, kept small: one short-keyed entry per runner. */
    private function snapshot(string $status, array $race): array
    {
        $runners = [];

        foreach ($race['runners'] ?? [] as $r) {
            $runners[] = array_filter([
                'n'   => isset($r['number']) ? (string) $r['number'] : null,
                'nm'  => $r['name'] ?? null,
                'pos' => $r['position'] ?? null,
                'scr' => ! empty($r['scratched']) ? 1 : null,
                'bar' => $r['barrier'] ?? null,
                'odd' => isset($r['odds']) && is_numeric($r['odds']) ? (float) $r['odds'] : null,
                'frm' => $r['form'] ?? null,
                'wt'  => $r['weight'] ?? null,
                'age' => $r['age'] ?? null,
                'sex' => $r['sex'] ?? null,
                'j'   => $r['jockey'] ?? null,
                't'   => $r['trainer'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }

        return [
            'status'   => $status,
            'distance' => isset($race['distance']) && is_numeric($race['distance']) ? (int) $race['distance'] : null,
            'runners'  => $runners,
        ];
    }
}
