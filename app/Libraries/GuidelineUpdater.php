<?php

namespace App\Libraries;

use Config\Ai;

/**
 * How the race analysis guidelines grow (used by ReviewInsightsService::generate()). The AI never writes the whole
 * list: it proposes changes, and this class applies them to the guidelines already in use, so one the AI does not
 * mention stays word for word.
 *
 * Each wording has a track record, counted from the reviews: how often analyses cited it, how many of those tips hit
 * against the usual rate for the same race types, and how often the reviewer said it helped or hurt.
 *  - proven:  cited in enough races, helped more than it hurt, and hits at least as often as usual
 *  - failing: cited in enough races, hurt more than it helped, and hits less often than usual
 *  - retiring: failing, and hurt so often and so much more than it helped that the next update takes it out by itself
 *  - no_effect: the reviewer mostly said it made no difference
 *  - mixed / new: none of these, or cited too few times to say
 * Its score is helped minus hurt (no effect counts 0).
 *
 * Each guideline has versions, one per wording (lineages()), each with its own record, so a change that made it worse
 * shows. A failing one gets a proven earlier version back, or may be refined; it is retired when it keeps hurting or
 * when too many of its versions have failed. Only one version of a guideline is in use at a time: the best one.
 *
 * Proven guidelines from past versions come back by themselves (unless an admin removed them). A guideline in use is
 * changed only when it is failing (or retiring) and the AI names a review where it hurt: proven ones are locked, and ones that
 * cannot be judged yet are left alone. No AI or database calls here.
 */
class GuidelineUpdater
{
    /** Earlier wordings remembered per guideline ('was'). */
    private const MAX_WAS = 5;

    /** Two guidelines for the same races this alike (similar_text percent) count as the same one. */
    private const SAME_PERCENT = 85;

    /** Reworded guidelines saved before earlier wordings were remembered: this alike (similar_text percent) = the same guideline. */
    private const VERSION_PERCENT = 68;

    /** Shorter wordings are not compared: a few shared words make them look alike. */
    private const VERSION_LENGTH = 40;

    /** status() => [label, badge class, what it means] */
    public const STATUSES = [
        'proven'    => ['Proven', 'badge-success', 'Helps more than it hurts and its tips hit at least as often as usual. Locked.'],
        'mixed'     => ['Mixed', 'badge-pending', 'No clear result yet. Left alone.'],
        'no_effect' => ['No effect', 'badge-user', 'Mostly made no difference. First to go when the list is full.'],
        'failing'   => ['Failing', 'badge-error', 'Hurts more than it helps and its tips hit less than usual. The next update may refine it.'],
        'retiring'  => ['Retiring', 'badge-error', 'Keeps hurting and its tips hit less than usual. The next update retires it, unless it refines it or puts a proven earlier version back.'],
        'new'       => ['On trial', 'badge-user', 'Used in too few reviewed races to judge.'],
    ];

    public static function key(string $text): string
    {
        return mb_strtolower(trim($text));
    }

    /**
     * Track record per guideline wording, by key().
     *
     * @param array              $rows     reviewed analyses (RaceAnalysisModel::reviewed())
     * @param array<string,array> $versions guideline version id => ['list' => guidelines, ...]
     *
     * @return array<string, array{attached: int, cited: int, hits: int, usual_pct: int, hit_pct: int, helped: int, hurt: int, no_effect: int, scored: int, importance: ?float, too_high: int, too_low: int}>
     *         importance: average points (0-10) the analyses gave it for the race; too_high / too_low: the reviewer disagreed
     */
    public static function records(array $rows, array $versions): array
    {
        $blank = ['attached' => 0, 'cited' => 0, 'hits' => 0, 'helped' => 0, 'hurt' => 0, 'no_effect' => 0, 'scored' => 0, 'importance' => 0, 'too_high' => 0, 'too_low' => 0, 'types' => []];
        $out   = $usual = [];

        foreach ($rows as $row) {
            $review   = json_decode((string) ($row['review'] ?? ''), true) ?: [];
            $analysis = json_decode((string) ($row['analysis'] ?? ''), true) ?: [];
            $type     = (string) ($row['discipline'] ?? '');
            $hit      = ReviewInsightsService::hit($review, $analysis);

            $usual[$type] ??= ['races' => 0, 'hits' => 0];
            $usual[$type]['races']++;
            $usual[$type]['hits'] += $hit ? 1 : 0;

            // In the prompt of this analysis, cited or not
            $band = (string) ($review['profile']['race']['distance_band'] ?? '');
            foreach ($versions[$row['guideline_id'] ?? '']['list'] ?? [] as $g) {
                if (ReviewInsightsService::appliesTo($g, $type, $band)) {
                    $k       = self::key((string) $g['text']);
                    $out[$k] ??= $blank;
                    $out[$k]['attached']++;
                }
            }

            // Importance points given before rating (analyses made before that have none)
            foreach ((array) ($analysis['guideline_scores'] ?? []) as $g) {
                if (isset($g['text'], $g['points'])) {
                    $k       = self::key((string) $g['text']);
                    $out[$k] ??= $blank;
                    $out[$k]['scored']++;
                    $out[$k]['importance'] += (int) $g['points'];
                }
            }
            foreach ((array) ($review['guideline_scores_check'] ?? []) as $c) {
                $k = self::key((string) ($c['text'] ?? ''));
                if (isset($out[$k]) && in_array($c['verdict'] ?? '', ['too_high', 'too_low'], true)) {
                    $out[$k][$c['verdict']]++;
                }
            }

            $cited = [];
            AnalysisStats::countReferences($cited, $analysis, $review, $hit, []);
            foreach ($cited as $c) {
                if ($c['kind'] !== 'guideline') {
                    continue;
                }
                $k       = self::key($c['label']);
                $out[$k] ??= $blank;
                $out[$k]['cited']++;
                $out[$k]['hits']      += $c['hits'];
                $out[$k]['helped']    += $c['helped'];
                $out[$k]['hurt']      += $c['hurt'];
                $out[$k]['no_effect'] += $c['noEffect'];
                $out[$k]['types'][$type] = ($out[$k]['types'][$type] ?? 0) + 1;
            }
        }

        // The hit rate to beat: the usual one of the same mix of race types
        foreach ($out as &$r) {
            $expected = 0.0;
            foreach ($r['types'] as $type => $n) {
                $expected += $n * $usual[$type]['hits'] / $usual[$type]['races'];
            }
            $r['usual_pct'] = $r['cited'] ? (int) round($expected / $r['cited'] * 100) : 0;
            $r['hit_pct']   = $r['cited'] ? (int) round($r['hits'] / $r['cited'] * 100) : 0;
            $r['importance'] = $r['scored'] ? round($r['importance'] / $r['scored'], 1) : null;
            unset($r['types']);
        }
        unset($r);

        return $out;
    }

    /** Helped minus hurt; no effect counts 0. */
    public static function score(?array $record): int
    {
        return ($record['helped'] ?? 0) - ($record['hurt'] ?? 0);
    }

    /** One of STATUSES (see the class comment). */
    public static function status(?array $record, Ai $config): string
    {
        return match (true) {
            $record === null || $record['cited'] < $config->insightsTrackMin                             => 'new',
            $record['helped'] > $record['hurt'] && $record['hit_pct'] >= $record['usual_pct']            => 'proven',
            $record['hurt'] >= $config->insightsRetireHurt && $record['hurt'] >= 2 * $record['helped']
                && $record['hit_pct'] < $record['usual_pct']                                             => 'retiring',
            $record['hurt'] > $record['helped'] && $record['hit_pct'] < $record['usual_pct']             => 'failing',
            $record['no_effect'] > $record['helped'] + $record['hurt']                                   => 'no_effect',
            default                                                                                      => 'mixed',
        };
    }

    private static function failed(string $status): bool
    {
        return in_array($status, ['failing', 'retiring'], true);
    }

    /**
     * The versions of every guideline ever saved, worked out from the saved lists: a wording belongs to the guideline
     * that names it as an earlier one ('was'), or whose latest wording it closely resembles when that one was out of use.
     *
     * @param array<string,array> $versions every saved list, oldest first: ['list', 'manual', 'at' => saved when]
     *
     * @return list<array{versions: list<array>, active: list<string>, last: ?string, end: string, failed: int}>
     *         versions, v1 first: key, text, g, from, record, score, status, change (better | worse | same than the one
     *         before; null = too early to say); active: keys in use now; last: when it left use; end: why ('' in use,
     *         merged, hand, failed, dropped); failed: how many of its versions failed
     */
    public static function lineages(array $versions, array $records, Ai $config): array
    {
        $family = $out = $active = [];

        foreach ($versions as $v) {
            $now = [];
            foreach ($v['list'] as $g) {
                $now[self::key((string) $g['text'])] = $g;
            }
            $inUse = array_intersect_key($family, $now); // guidelines that keep a wording they already had
            foreach (array_diff_key($active, $now) as $k => $_) {
                $out[$family[$k]]['last'] = $v['at'] ?? null;
                $out[$family[$k]]['end']  = $v['manual'] ? 'hand' : 'dropped';
            }

            $fresh = array_diff_key($now, $family);
            foreach ($fresh as $k => $g) {
                foreach ($g['was'] ?? [] as $old) {
                    if (isset($family[self::key($old)])) {
                        $inUse[$k] = $family[self::key($old)];
                        break;
                    }
                }
            }

            // The rest by likeness, closest pairs first, each guideline once
            $pairs = [];
            foreach (array_diff_key($fresh, $inUse) as $k => $g) {
                foreach ($out as $i => $f) {
                    $latest = end($f['versions']);
                    if (! in_array($i, $inUse, true) && self::sameType($latest['g'], $g) && min(strlen((string) $k), strlen($latest['key'])) >= self::VERSION_LENGTH) {
                        similar_text($latest['key'], (string) $k, $percent);
                        if ($percent >= self::VERSION_PERCENT) {
                            $pairs[] = [$percent, $k, $i];
                        }
                    }
                }
            }
            usort($pairs, static fn ($a, $b) => $b[0] <=> $a[0]);
            foreach ($pairs as [, $k, $i]) {
                if (! isset($inUse[$k]) && ! in_array($i, $inUse, true)) {
                    $inUse[$k] = $i;
                }
            }

            foreach ($fresh as $k => $g) {
                $family[$k] = $inUse[$k] ?? count($out);
                $out[$family[$k]]['versions'][] = ['key' => (string) $k, 'text' => $g['text'], 'g' => $g, 'from' => $v['at'] ?? null];
            }
            $active = $now;
        }

        $merged = [];
        foreach ($active as $g) {
            $merged += array_fill_keys(array_map([self::class, 'key'], $g['was'] ?? []), true);
        }

        foreach ($out as &$f) {
            $before = null;
            foreach ($f['versions'] as &$w) {
                $r = $records[$w['key']] ?? null;
                $w += ['record' => $r, 'score' => self::score($r), 'status' => self::status($r, $config), 'change' => null];
                if ($r !== null && $r['cited'] >= $config->insightsTrackMin) {
                    // Per race cited, so a version used longer does not look better for that alone
                    $net         = $w['score'] / $r['cited'];
                    $w['change'] = $before === null ? null : ['worse', 'same', 'better'][($net <=> $before) + 1];
                    $before      = $net;
                }
            }
            unset($w);

            $latest      = end($f['versions']);
            $f['active'] = array_values(array_filter(array_column($f['versions'], 'key'), static fn ($k) => isset($active[$k])));
            $f['failed'] = count(array_filter($f['versions'], static fn ($w) => self::failed($w['status'])));
            $f['last']   = $f['active'] ? null : ($f['last'] ?? null);
            $f['end']    = match (true) {
                $f['active'] !== []             => '',
                isset($merged[$latest['key']])  => 'merged',
                $f['end'] === 'hand'            => 'hand',
                self::failed($latest['status']) => 'failed',
                default                         => 'dropped',
            };
        }
        unset($f);

        return $out;
    }

    /** The guideline (one of lineages()) a wording belongs to, or null. */
    public static function lineageOf(array $lineages, string $text): ?array
    {
        foreach ($lineages as $f) {
            if (in_array(self::key($text), array_column($f['versions'], 'key'), true)) {
                return $f;
            }
        }

        return null;
    }

    /** True when both are for the same race type, or one is for every race. */
    private static function sameType(array $a, array $b): bool
    {
        [$x, $y] = [$a['applies_to'] ?? 'all', $b['applies_to'] ?? 'all'];

        return $x === $y || $x === 'all' || $y === 'all';
    }

    /**
     * What an update starts from: the guidelines in use (G1, G2…) and proven ones from past versions to bring back
     * (P1, P2…). A failing guideline with a proven earlier version gets the best of those back.
     *
     * @param list<array>         $current  the list in use
     * @param array<string,array> $versions every version, oldest first: ['list' => guidelines, 'manual' => edited by hand]
     *
     * @return array{entries: array<string, array>, reverted: list<array>, merged: list<array>, past: list<array>, blocked: list<array>, lineages: list<array>}
     *         entries: id => ['g' => guideline, 'past' => bool, 'failed' => how many of its versions failed]; past: the other past wordings with their results, most
     *         cited first; blocked: those that failed or were removed by an admin, which must not be suggested again
     */
    public static function start(array $current, array $versions, array $records, Ai $config): array
    {
        $status = static fn (string $key): string => self::status($records[$key] ?? null, $config);

        // Every past wording, and those an admin took out by hand: they stay out
        $pool = $removed = $previous = [];
        foreach ($versions as $v) {
            $now = [];
            foreach ($v['list'] as $g) {
                $k       = self::key((string) $g['text']);
                $now[$k] = $pool[$k] = $g;
                unset($removed[$k]);
            }
            if ($v['manual']) {
                foreach (array_diff_key($previous, $now) as $k => $g) {
                    $removed += array_fill_keys([$k, ...array_map([self::class, 'key'], $g['was'] ?? [])], true);
                }
            }
            $previous = $now;
        }

        $lineages = self::lineages($versions, $records, $config);
        $family   = [];
        foreach ($lineages as $id => $f) {
            $family += array_fill_keys(array_column($f['versions'], 'key'), $id);
        }

        // Several versions of one guideline in use: the best one stays (proven first, then the higher score)
        $rank = array_flip(['proven', 'mixed', 'new', 'no_effect', 'failing', 'retiring']);
        $best = $merged = [];
        foreach ($current as $g) {
            $k  = self::key($g['text']);
            $id = $family[$k] ?? $k;
            if (! isset($best[$id]) || [$rank[$status($k)], -self::score($records[$k] ?? null)]
                < [$rank[$status(self::key($best[$id]['text']))], -self::score($records[self::key($best[$id]['text'])] ?? null)]) {
                $best[$id] = $g;
            }
        }

        $entries  = $reverted = $known = [];
        foreach (array_values($current) as $i => $g) {
            $keep = $best[$family[self::key($g['text'])] ?? self::key($g['text'])];
            if (self::key($keep['text']) !== self::key($g['text'])) {
                $merged[] = ['from' => $g['text'], 'to' => $keep['text'], 'reason' => 'Two versions of the same guideline were in use: the better one stays.'];
                continue;
            }
            $own     = self::lineageOf($lineages, $g['text']);
            $earlier = array_values(array_unique([...array_map([self::class, 'key'], $g['was'] ?? []), ...array_column($own['versions'] ?? [], 'key')]));
            $known  += array_fill_keys([self::key($g['text']), ...$earlier], true);
            if (self::failed($status(self::key($g['text'])))) {
                usort($earlier, static fn ($a, $b) => self::score($records[$b] ?? null) <=> self::score($records[$a] ?? null));
                foreach ($earlier as $k) {
                    if (isset($pool[$k]) && ! isset($removed[$k]) && $status($k) === 'proven') {
                        $reverted[] = ['from' => $g['text'], 'to' => $pool[$k]['text']];
                        $g          = self::remember($pool[$k], [$g['text'], ...($g['was'] ?? [])]);
                        break;
                    }
                }
            }
            $entries['G' . ($i + 1)] = ['g' => $g, 'past' => false, 'failed' => $own['failed'] ?? 0];
        }

        $proven = array_filter($pool, static fn ($g, $k) => ! isset($known[$k]) && ! isset($removed[$k]) && $status((string) $k) === 'proven', ARRAY_FILTER_USE_BOTH);
        uksort($proven, static fn ($a, $b) => [$records[$b]['helped'] - $records[$b]['hurt'], $records[$b]['hit_pct']]
            <=> [$records[$a]['helped'] - $records[$a]['hurt'], $records[$a]['hit_pct']]);

        $n    = 0;
        $back = []; // guidelines already brought back: one version of each, the best scored
        foreach ($proven as $k => $g) {
            if ($n >= $config->insightsMaxRestored) {
                break;
            }
            if (! isset($back[$family[$k]]) && ! self::has($entries, $g)) {
                $back[$family[$k]]   = true;
                $entries['P' . ++$n] = ['g' => $g, 'past' => true];
            }
        }

        $used = array_fill_keys(array_map(static fn ($e) => self::key($e['g']['text']), $entries), true);
        $past = $blocked = [];
        foreach (array_diff_key($pool, $used) as $k => $g) {
            $k      = (string) $k;
            $past[] = ['text' => $g['text'], 'applies_to' => ReviewInsightsService::scopeLabel($g), 'status' => $status($k)]
                + (isset($removed[$k]) ? ['removed_by_admin' => true] : []) + (isset($records[$k]) ? ['record' => $records[$k]] : []);
            if (isset($removed[$k]) || self::failed($status($k))) {
                $blocked[] = $g;
            }
        }
        usort($past, static fn ($a, $b) => ($b['record']['cited'] ?? 0) <=> ($a['record']['cited'] ?? 0));

        return ['entries' => $entries, 'reverted' => $reverted, 'merged' => $merged, 'past' => $past, 'blocked' => $blocked, 'lineages' => $lineages];
    }

    /**
     * Applies the AI's proposed changes to start()'s entries. Anything not mentioned is kept as it is, except that
     * guidelines that keep hurting are retired here, whether the AI said so or not.
     *
     * @param array       $changes   the AI's list: action refine | merge | retire, by id
     * @param list<array> $additions new guidelines, already checked for support (ReviewInsightsService)
     * @param array<string, list<string>> $hurtIn  hurtIn(): the reviews in which each wording hurt
     * @param list<array>                 $refused additions already refused, for the log
     *
     * @return array{list: list<array>, log: array<string, list<array>>} log: what changed, for the report
     */
    public static function apply(array $start, array $changes, array $additions, array $records, Ai $config, array $hurtIn = [], array $refused = []): array
    {
        $entries = $start['entries'];
        $status  = static fn (array $e): string => self::status($records[self::key($e['g']['text'])] ?? null, $config);
        $limit   = max($config->insightsMaxGuidelines, count(array_filter($entries, static fn ($e) => ! $e['past'])));
        $log     = ['reverted' => $start['reverted'], 'refined' => [], 'merged' => $start['merged'], 'restored' => [], 'added' => [], 'retired' => [], 'refused' => $refused];
        $str     = static fn ($v, int $max): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $done    = [];

        // Why a guideline in use may not be changed, or null when its record and the named reviews both say it should be
        $refuse = static function (string $id, array $c) use (&$entries, $status, $hurtIn): ?string {
            $state = $status($entries[$id]);
            $named = array_intersect(self::reviewIds($c), $hurtIn[self::key($entries[$id]['g']['text'])] ?? []);

            return match (true) {
                $state === 'proven'  => 'Locked: it is proven.',
                $state === 'new'     => 'Left alone: cited in too few races to judge.',
                ! self::failed($state) => 'Left alone: its record does not show that it fails.',
                $named === []        => 'Left alone: no review was named in which it hurt.',
                default              => null,
            };
        };

        foreach ($changes as $c) {
            $id = is_array($c) ? strtoupper($str($c['id'] ?? '', 6)) : '';
            if (! isset($entries[$id]) || isset($done[$id])) {
                continue;
            }
            $done[$id] = true;
            $text      = $str($c['text'] ?? '', 400);
            $reason    = $str($c['reason'] ?? '', 300);
            $g         = $entries[$id]['g'];

            switch (strtolower($str($c['action'] ?? '', 10))) {
                case 'refine':
                    $new     = self::reword($entries, $id, $text, $c);
                    $refusal = $refuse($id, $c) ?? match (true) {
                        ($entries[$id]['failed'] ?? 0) >= $config->insightsMaxFailed => "Not refined again: {$entries[$id]['failed']} versions of it have failed.",
                        self::listed($start['blocked'], $new)                        => 'Not refined: that wording failed before, or an admin removed it.',
                        default                                                      => null,
                    };
                    if ($refusal !== null) {
                        $log['refused'][] = ['text' => $g['text'], 'reason' => $refusal];
                    } elseif ($new !== $g) {
                        $entries[$id]['g'] = $new;
                        $log['refined'][]  = ['from' => $g['text'], 'to' => $new['text'], 'reason' => $reason];
                    }
                    break;

                case 'merge':
                    $into   = strtoupper($str($c['into'] ?? '', 6));
                    $target = $entries[$into] ?? null;
                    if ($target === null || $into === $id || ! self::overlap($g, $target['g'])) {
                        break;
                    }
                    // The one kept keeps its wording. A past one may give way to a proven one; one in use only when it fails
                    $refusal = $entries[$id]['past']
                        ? ($status($target) === 'proven' ? null : 'Not merged: it is proven and the other is not.')
                        : $refuse($id, $c);
                    if ($refusal !== null) {
                        $log['refused'][] = ['text' => $g['text'], 'reason' => $refusal];
                        break;
                    }
                    unset($entries[$id]);
                    $entries[$into]['g'] = self::remember($target['g'], [$g['text'], ...($g['was'] ?? [])]);
                    $log['merged'][]     = ['from' => $g['text'], 'to' => $target['g']['text'], 'reason' => $reason];
                    break;

                case 'retire':
                    $refusal = $entries[$id]['past'] ? null : $refuse($id, $c);
                    if ($refusal === null) {
                        unset($entries[$id]);
                        $log['retired'][] = ['text' => $g['text'], 'reason' => $reason];
                    } else {
                        $log['refused'][] = ['text' => $g['text'], 'reason' => $refusal];
                    }
                    break;
            }
        }

        // Kept hurting, and neither refined nor put back to a proven version: out
        foreach ($entries as $id => $e) {
            $state = $status($e);
            if ($e['past'] || ! ($state === 'retiring' || ($state === 'failing' && ($e['failed'] ?? 0) >= $config->insightsMaxFailed))) {
                continue;
            }
            $r = $records[self::key($e['g']['text'])];
            unset($entries[$id]);
            $log['retired'][] = ['text' => $e['g']['text'], 'record' => $r, 'reason' => 'Retired by the system: '
                . ($state === 'retiring' ? "it hurt {$r['hurt']} times and helped {$r['helped']}." : "{$e['failed']} versions of it have failed.")];
            $start['blocked'][] = $e['g'];
        }

        $n = 0;
        foreach ($additions as $g) {
            if ($n >= $config->insightsMaxNew) {
                $log['refused'][] = ['text' => $g['text'], 'reason' => "Not added: at most {$config->insightsMaxNew} new guidelines per update."];
            } elseif (self::listed($start['blocked'], $g)) {
                $log['refused'][] = ['text' => $g['text'], 'reason' => 'Not added: it failed before, or an admin removed it.'];
            } elseif (! self::has($entries, $g)) {
                $entries['N' . ++$n] = ['g' => $g, 'past' => false];
            }
        }

        // Full: a newcomer may only take the place of a guideline that had a fair trial and was no help
        while (count($entries) > $limit) {
            $weakest = null;
            foreach ($entries as $id => $e) {
                $r = $records[self::key($e['g']['text'])] ?? null;
                if ($id[0] === 'G' && $r !== null && $r['attached'] >= $config->insightsTrialRaces && $r['hurt'] >= $r['helped'] && $status($e) !== 'proven'
                    && ($weakest === null || $r['helped'] - $r['hurt'] < $weakest[1])) {
                    $weakest = [$id, $r['helped'] - $r['hurt']];
                }
            }
            $id   = $weakest[0] ?? array_key_last($entries);
            $text = $entries[$id]['g']['text'];
            if ($weakest !== null) {
                $log['retired'][] = ['text' => $text, 'reason' => 'Made room: no help in ' . $records[self::key($text)]['attached'] . ' races.'];
            } else {
                $log['refused'][] = ['text' => $text, 'reason' => "Not added: the list is full ({$limit})."];
            }
            unset($entries[$id]);
        }

        foreach ($entries as $id => $e) {
            if ($id[0] === 'N') {
                $log['added'][] = ['text' => $e['g']['text']];
            } elseif ($id[0] === 'P') {
                $log['restored'][] = ['text' => $e['g']['text']] + (isset($records[self::key($e['g']['text'])]) ? ['record' => $records[self::key($e['g']['text'])]] : []);
            }
        }

        return ['list' => array_values(array_column($entries, 'g')), 'log' => array_filter($log)];
    }

    /**
     * The reviews in which each guideline wording hurt, by key(). Reviews are named R1, R2… in the order given.
     *
     * @return array<string, list<string>>
     */
    public static function hurtIn(array $rows): array
    {
        $out = [];
        foreach (array_values($rows) as $i => $row) {
            foreach ((array) ((json_decode((string) ($row['review'] ?? ''), true) ?: [])['references_check'] ?? []) as $c) {
                if (is_array($c) && ($c['kind'] ?? '') === 'guideline' && ($c['verdict'] ?? '') === 'hurt') {
                    $out[self::key((string) $c['text'])][] = 'R' . ($i + 1);
                }
            }
        }

        return $out;
    }

    /**
     * Additions backed by enough named reviews of races they apply to; 'support' becomes that count, not the AI's word.
     *
     * @return array{0: list<array>, 1: list<array>} the backed ones, and the refused ones for the log
     */
    public static function backed(array $additions, array $rows, Ai $config): array
    {
        $ok = $refused = [];
        foreach ($additions as $g) {
            $named = array_filter(self::reviewIds($g), static function (string $id) use ($g, $rows): bool {
                $row = $rows[(int) substr($id, 1) - 1] ?? null;
                if ($row === null) {
                    return false;
                }
                $scope = is_string($g['applies_to'] ?? null) && isset(ReviewInsightsService::SCOPES[$g['applies_to']]) ? $g['applies_to'] : 'all';

                return $scope === 'all' || $scope === (string) ($row['discipline'] ?? '');
            });
            if (count($named) >= $config->insightsMinSupport) {
                $ok[] = ['support' => count($named)] + $g;
            } elseif (is_scalar($g['text'] ?? null)) {
                $refused[] = ['text' => mb_substr((string) $g['text'], 0, 400), 'reason' => 'Not added: only ' . count($named) . " matching reviews named, {$config->insightsMinSupport} needed."];
            }
        }

        return [$ok, $refused];
    }

    /** The review ids (R1, R2…) a change names, each once. */
    private static function reviewIds(array $change): array
    {
        $ids = array_map(static fn ($v) => is_scalar($v) ? strtoupper(trim((string) $v)) : '', (array) ($change['reviews'] ?? []));

        return array_values(array_unique(array_filter($ids, static fn ($v) => preg_match('/^R[1-9]\d*$/', $v) === 1)));
    }

    /** "2 refined, 1 brought back, 3 added", or "no changes". */
    public static function describe(array $log): string
    {
        $labels = ['refined' => 'refined', 'reverted' => 'put back to an earlier wording', 'merged' => 'merged', 'restored' => 'brought back', 'added' => 'added', 'retired' => 'retired'];
        $parts  = [];
        foreach ($labels as $k => $label) {
            if (! empty($log[$k])) {
                $parts[] = count($log[$k]) . ' ' . $label;
            }
        }

        return $parts === [] ? 'no changes' : implode(', ', $parts);
    }

    /** Entry $id with new wording and, when the change names a valid one, new scope. Its record starts afresh; the old wording is remembered. */
    private static function reword(array $entries, string $id, string $text, array $change): array
    {
        $g = $entries[$id]['g'];
        unset($entries[$id]);

        if (is_string($change['applies_to'] ?? null) && isset(ReviewInsightsService::SCOPES[$change['applies_to']])) {
            $scope = ['applies_to' => $change['applies_to'], 'distance' => is_string($change['distance'] ?? null) ? $change['distance'] : ''];
            $g     = array_filter(array_replace($g, $scope), static fn ($v) => $v !== '');
        }
        if ($text === '' || self::key($text) === self::key($g['text']) || in_array(self::key($text), array_map(static fn ($e) => self::key($e['g']['text']), $entries), true)) {
            return $g;
        }

        return self::remember(['text' => $text] + $g, [$g['text']]);
    }

    /** Adds earlier wordings to a guideline, without repeats or its own text. */
    private static function remember(array $g, array $texts): array
    {
        $was = [];
        foreach ([...$texts, ...($g['was'] ?? [])] as $t) {
            if (self::key($t) !== self::key($g['text'])) {
                $was[self::key($t)] ??= $t;
            }
        }

        return array_replace($g, ['was' => array_slice(array_values($was), 0, self::MAX_WAS)]);
    }

    /** True when the guidelines reach some of the same races. */
    private static function overlap(array $a, array $b): bool
    {
        [$x, $y] = [$a['applies_to'] ?? 'all', $b['applies_to'] ?? 'all'];

        return $x === 'all' || $y === 'all' || ($x === $y && (empty($a['distance']) || empty($b['distance']) || $a['distance'] === $b['distance']));
    }

    /** True when $g is one of these guidelines, or nearly the same words for the same races. */
    private static function listed(array $guidelines, array $g): bool
    {
        return self::has(array_map(static fn ($x) => ['g' => ['was' => []] + $x], $guidelines), $g);
    }

    /** True when the entries already hold this guideline: the same or an earlier wording, or nearly the same words for the same races. */
    private static function has(array $entries, array $g): bool
    {
        $key = self::key($g['text']);
        foreach ($entries as $e) {
            if (in_array($key, array_map([self::class, 'key'], [$e['g']['text'], ...($e['g']['was'] ?? [])]), true)) {
                return true;
            }
            if (ReviewInsightsService::scopeLabel($e['g']) === ReviewInsightsService::scopeLabel($g)) {
                similar_text($key, self::key($e['g']['text']), $percent);
                if ($percent >= self::SAME_PERCENT) {
                    return true;
                }
            }
        }

        return false;
    }
}
