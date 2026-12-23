<?php

namespace App\Libraries;

use App\Models\AiGuidelineModel;
use App\Models\RaceAnalysisModel;
use App\Models\RaceProfileModel;

/**
 * What the checklist builder learns from: every resulted race, every post-race review and every guideline version.
 *
 * The system does the counting (signals(), guidelines()); the AI only gets the results plus condensed review notes.
 * Read-only and one way: the checklist learns from this data, nothing of the checklist goes back into it.
 */
class ChecklistEvidence
{
    /** Most rows read of each kind (newest first). */
    private const MAX_ROWS = 5000;

    /** Runners a signal needs before it is reported for a race type, and for one distance band or track condition. */
    public const MIN_RUNNERS       = 30;
    public const MIN_RUNNERS_SPLIT = 40;

    /** A split is only reported when its winners differ from the market's expectation by this many standard errors. */
    public const MIN_SPLIT_Z = 1.5;

    /** Splits reported per race type, and past guidelines reported, at most. */
    private const MAX_SPLITS = 15;
    private const MAX_PAST   = 40;

    /** Signals worked out here, on top of the RaceProfiler traits that can be read from a stored result. */
    private const OWN_SIGNALS = [
        'last_unplaced' => 'Finished 6th or worse last start',
        'places3'       => '3+ top-3 finishes in its last 5',
        'no_place5'     => 'No top-3 finish in its last 5 (3+ starts)',
        'resuming'      => 'Resuming from a spell (form ends in x)',
        'top_weight'    => 'Top weight of the field (alone or shared by two)',
        'light_weight'  => 'Among the 3 lightest weights',
    ];

    public function __construct(
        private ?RaceAnalysisModel $analyses = null,
        private ?RaceProfileModel $profiles = null,
        private ?AiGuidelineModel $guidelines = null,
        private ?ReviewInsightsService $insights = null,
    ) {
        $this->analyses   ??= new RaceAnalysisModel();
        $this->profiles   ??= new RaceProfileModel();
        $this->guidelines ??= new AiGuidelineModel();
        $this->insights   ??= new ReviewInsightsService();
    }

    /** How much there is to learn from, for the admin page. @return array{races: int, reviews: int, guidelines: int, versions: int} */
    public function counts(): array
    {
        return [
            'races'      => (int) ($this->analyses->select('COUNT(DISTINCT race_id) AS n')->where('settled_at IS NOT NULL')->like('outcome', '"status":"resulted"')->first()['n'] ?? 0),
            'reviews'    => $this->analyses->countReviewed(),
            'guidelines' => count($this->insights->current()['list'] ?? []),
            'versions'   => $this->guidelines->countAllResults(),
        ];
    }

    /**
     * All of it as message parts for the builder, with what was used.
     *
     * @return array{parts: list<array>, used: array{races: int, reviews: int, notes: int, guidelines: int}}
     */
    public function collect(): array
    {
        $races = $this->analyses->select('race_id, discipline, outcome, pre_race')
            ->where('settled_at IS NOT NULL')->like('outcome', '"status":"resulted"')
            ->orderBy('race_date', 'DESC')->findAll(self::MAX_ROWS);
        $tracks  = array_column($this->profiles->select('race_id, track')->findAll(self::MAX_ROWS), 'track', 'race_id');
        $signals = self::signals($races, $tracks);

        $reviews    = $this->analyses->reviewed(self::MAX_ROWS);
        $notes      = self::notes($reviews, config('Ai')->checklistReviewChars);
        $guidelines = self::guidelines($reviews, $this->guidelines->lists());

        $winners = [];
        foreach (['T', 'H', 'G'] as $type) {
            $s = $this->profiles->stats(['discipline' => $type]);
            if ($s['races'] > 0) {
                $winners[$type] = ['races' => $s['races'], 'traits' => $s['edges'], 'winning_types' => array_slice(array_map(
                    static fn ($t) => ['type' => $t['label'], 'wins' => $t['wins']], $s['types']), 0, 8)];
            }
        }

        $errors = $this->insights->errorCounts($reviews);
        foreach ($errors['tags'] as &$t) {
            unset($t['by_band'], $t['by_type']);
        }
        unset($t);

        $parts = [
            "Signals measured over every resulted race with odds (exact, worked out by the system), by race type (T thoroughbred, H harness, G greyhound). "
                . "runners = runners showing the signal, wins = how many won, expected = how many the market expected to win (sum of odds-implied chances), "
                . "z = how far wins are from expected in standard errors. |z| under 2 can easily be chance. \"splits\" are the same signals at one distance band "
                . "or track condition, only the most unusual ones out of many checked, so expect some to be luck:\n" . self::json($signals['types']),
            "Winners compared with their fields (exact), by race type. expected = winners if every runner had the same chance, lift = wins ÷ expected. This is NOT "
                . "corrected for the market: a high lift shows the trait goes with winning, not that the market misses it. Price moves, speed map position, prize money and best "
                . "times are only measured here:\n" . self::json($winners),
            "Guidelines learnt from the reviews, with their records over all reviewed races: cited = races where one was used, helped / hurt = the reviewer's verdict, "
                . "hit_pct against usual_pct = the tips' hit rate in those races against normal. \"in_use\" are the current ones; \"past\" are earlier ones that proved good or failed. "
                . "Turn what the proven ones say into items; do not repeat the mistakes of the failing ones:\n" . self::json($guidelines),
            "Analysis mistakes tagged in the post-race reviews (exact counts):\n" . self::json($errors),
            "Notes from the post-race reviews, newest first ({$notes['count']} of " . count($reviews) . " reviews; every race is counted in the figures above). These are another AI's opinions "
                . "written after the result was known: use them for ideas, and trust the measured figures where they disagree. One line per race:\n" . $notes['text'],
        ];

        return [
            'parts' => array_map(static fn ($t) => ['type' => 'text', 'text' => $t], $parts),
            'used'  => ['races' => $signals['races'], 'reviews' => count($reviews), 'notes' => $notes['count'], 'guidelines' => count($guidelines['in_use']) + count($guidelines['past'])],
        ];
    }

    /**
     * Wins against what the market expected, per signal and race type. Races without a usable market are left out, a
     * race analysed by several users counts once, and runners scratched after the analysis are taken out of the market.
     *
     * @param list<array>            $rows   race_analyses rows: race_id, discipline, outcome, pre_race
     * @param array<string, ?string> $tracks race id => track condition
     *
     * @return array{races: int, types: array<string, array{races: int, signals: list<array>, splits: list<array>}>}
     */
    public static function signals(array $rows, array $tracks = []): array
    {
        $labels = RaceProfiler::TRAITS + self::OWN_SIGNALS;
        $seen   = $sum = $races = [];

        foreach ($rows as $row) {
            if (isset($seen[$row['race_id']])) {
                continue;
            }
            $outcome = json_decode((string) $row['outcome'], true) ?: [];
            $snap    = json_decode((string) $row['pre_race'], true) ?: [];
            $type    = (string) $row['discipline'];

            $prices  = array_column((array) ($snap['runners'] ?? []), 'odd', 'n');
            $runners = $won = [];
            foreach ((array) ($outcome['runners'] ?? []) as $r) {
                if (! isset($r['n']) || ! empty($r['scr'])) {
                    continue;
                }
                $n         = (string) $r['n'];
                $won[$n]   = (int) ($r['pos'] ?? 0) === 1;
                $runners[] = ['number' => $n, 'odds' => $prices[$n] ?? null, 'barrier' => $r['bar'] ?? null, 'form' => $r['frm'] ?? '', 'weight' => $r['wt'] ?? ''];
            }
            $market = MarketOdds::chances($runners);
            if ($market === null || ! in_array(true, $won, true) || ! in_array($type, ['T', 'H', 'G'], true)) {
                continue;
            }
            $seen[$row['race_id']] = true;
            $races[$type]          = ($races[$type] ?? 0) + 1;

            $traits  = RaceProfiler::runners(['discipline' => $type, 'runners' => $runners]);
            $weights = array_map(static fn ($r) => (float) $r['weight'] > 0 ? (float) $r['weight'] : null, array_column($runners, null, 'number'));
            $weights = $type === 'T' && count(array_unique($weights)) > 1 ? $weights : []; // set weights say nothing
            $known   = array_filter($weights);
            // Runners at least as heavy / as light as this one, itself included: big ties (near set weights) do not count
            $heavy   = array_map(static fn ($w) => count(array_filter($known, static fn ($o) => $o >= $w)), $known);
            $light   = array_map(static fn ($w) => count(array_filter($known, static fn ($o) => $o <= $w)), $known);
            $band    = RaceProfiler::distanceBand($type, is_numeric($outcome['distance'] ?? null) ? (float) $outcome['distance'] : null);
            $scopes  = array_filter(['', $band !== '' ? "distance: {$band}" : null, ! empty($tracks[$row['race_id']]) ? "track: {$tracks[$row['race_id']]}" : null], static fn ($s) => $s !== null);

            foreach ($runners as $r) {
                $n = $r['number'];
                if (! isset($market[$n])) {
                    continue; // unpriced: nothing to compare with
                }
                $form = RaceProfiler::form((string) $r['form']);
                $has  = array_merge($traits[$n]['traits'], array_keys(array_filter([
                    'last_unplaced' => $form['last'] !== null && $form['last'] >= 6,
                    'places3'       => $form['places5'] >= 3,
                    'no_place5'     => $form['starts'] >= 3 && $form['places5'] === 0,
                    'resuming'      => preg_match('/x$/i', trim((string) $r['form'])) === 1,
                    'top_weight'    => in_array($heavy[$n] ?? 0, [1, 2], true),
                    'light_weight'  => isset($light[$n]) && $light[$n] <= 3 && count($runners) > 6,
                ])));
                foreach ($has as $signal) {
                    foreach ($scopes as $scope) {
                        $s = &$sum[$type][$scope][$signal];
                        $s ??= ['runners' => 0, 'wins' => 0, 'expected' => 0.0, 'var' => 0.0];
                        $s['runners']++;
                        $s['wins']     += $won[$n] ? 1 : 0;
                        $s['expected'] += $market[$n];
                        $s['var']      += $market[$n] * (1 - $market[$n]);
                        unset($s);
                    }
                }
            }
        }

        $out = [];
        foreach ($races as $type => $count) {
            $signals = $splits = [];
            foreach ($sum[$type] ?? [] as $scope => $list) {
                foreach ($list as $signal => $s) {
                    $z   = $s['var'] > 0 ? round(($s['wins'] - $s['expected']) / sqrt($s['var']), 1) : 0.0;
                    $row = ['signal' => $labels[$signal], 'runners' => $s['runners'], 'wins' => $s['wins'], 'expected' => round($s['expected'], 1), 'z' => $z];
                    if ($scope === '') {
                        if ($s['runners'] >= self::MIN_RUNNERS) {
                            $signals[] = $row;
                        }
                    } elseif ($s['runners'] >= self::MIN_RUNNERS_SPLIT && abs($z) >= self::MIN_SPLIT_Z) {
                        $splits[] = ['only' => $scope] + $row;
                    }
                }
            }
            $byZ = static fn ($a, $b) => abs($b['z']) <=> abs($a['z']);
            usort($signals, $byZ);
            usort($splits, $byZ);
            $out[$type] = ['races' => $count, 'signals' => $signals, 'splits' => array_slice($splits, 0, self::MAX_SPLITS)];
        }

        return ['races' => array_sum($races), 'types' => $out];
    }

    /**
     * The guidelines in use and the past ones that proved good or failed, each with its record over all reviewed races.
     *
     * @param list<array> $reviews  RaceAnalysisModel::reviewed() rows
     * @param list<array> $versions AiGuidelineModel::lists(), oldest first
     */
    public static function guidelines(array $reviews, array $versions): array
    {
        $lists = [];
        foreach ($versions as $v) {
            $lists[$v['id']] = ['list' => array_values(array_filter(json_decode((string) $v['guidelines'], true) ?: [],
                static fn ($g) => is_array($g) && isset($g['text']) && isset(ReviewInsightsService::SCOPES[$g['applies_to'] ?? 'all'])))];
        }
        $records = GuidelineUpdater::records($reviews, $lists);
        $current = $lists === [] ? [] : end($lists)['list'];

        $describe = static function (array $g) use ($records): array {
            $r = $records[GuidelineUpdater::key((string) $g['text'])] ?? null;

            return ['text' => $g['text'], 'applies_to' => ReviewInsightsService::scopeLabel($g), 'status' => GuidelineUpdater::status($r, config('Ai'))]
                + array_intersect_key($r ?? [], array_flip(['cited', 'helped', 'hurt', 'hit_pct', 'usual_pct']));
        };

        $inUse = [];
        foreach ($current as $g) {
            $inUse[GuidelineUpdater::key((string) $g['text'])] = $describe($g);
        }
        $past = [];
        foreach ($lists as $v) {
            foreach ($v['list'] as $g) {
                $key = GuidelineUpdater::key((string) $g['text']);
                if (! isset($inUse[$key]) && ! isset($past[$key])) {
                    $past[$key] = $describe($g);
                }
            }
        }
        $past = array_filter($past, static fn ($g) => in_array($g['status'], ['proven', 'failing', 'retiring'], true));
        uasort($past, static fn ($a, $b) => $b['cited'] <=> $a['cited']);

        return ['in_use' => array_values($inUse), 'past' => array_slice(array_values($past), 0, self::MAX_PAST)];
    }

    /**
     * One line per review, newest first, until $maxChars is used: the kind of race, the winner, and what the review
     * learnt. Misses also say why the winner was missed.
     *
     * @return array{text: string, count: int}
     */
    public static function notes(array $reviews, int $maxChars): array
    {
        $cut   = static fn ($v, int $max) => mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', is_scalar($v) ? (string) $v : '')), 0, $max, '…');
        $lines = [];
        $used  = 0;

        foreach ($reviews as $row) {
            $review = json_decode((string) $row['review'], true) ?: [];
            $race   = $review['profile']['race'] ?? [];
            $winner = $review['profile']['winner'] ?? [];
            $hit    = ($review['verdict'] ?? '') === 'hit';

            $lessons = array_map(static fn ($l) => $cut($l, 170), array_slice(array_filter((array) ($review['lessons'] ?? []), 'is_scalar'), 0, 3));
            $parts   = array_filter([
                implode(' ', array_filter([$row['discipline'] ?? '', $race['distance_band'] ?? '', $race['track'] ?? '', $race['class'] ?? '', isset($race['pace']) ? "{$race['pace']} pace" : ''])),
                isset($winner['type_label']) ? 'winner: ' . $winner['type_label'] . (isset($winner['odds']) ? " \${$winner['odds']}" : '') . (isset($winner['price_move']) ? ", {$winner['price_move']}" : '') : '',
                ! $hit && ! empty($review['winner_missed']) ? 'missed: ' . $cut($review['winner_missed'], 260) : '',
                $lessons !== [] ? 'lessons: ' . implode('; ', $lessons) : '',
            ], static fn ($p) => $p !== '');
            $line = '- ' . implode(' | ', $parts);

            if ($used + mb_strlen($line) > $maxChars) {
                break;
            }
            $used   += mb_strlen($line) + 1;
            $lines[] = $line;
        }

        return ['text' => implode("\n", $lines), 'count' => count($lines)];
    }

    /** Compact: this is a lot of figures, and indentation would cost tokens. */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
