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
 *  - mixed / new: neither, or cited too few times to say
 *
 * Proven guidelines from past versions come back by themselves (unless an admin removed them). A guideline in use is
 * changed only when it is failing and the AI names a review where it hurt: proven ones are locked, and ones that
 * cannot be judged yet are left alone. No AI or database calls here.
 */
class GuidelineUpdater
{
    /** Earlier wordings remembered per guideline ('was'). */
    private const MAX_WAS = 5;

    /** Two guidelines for the same races this alike (similar_text percent) count as the same one. */
    private const SAME_PERCENT = 85;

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
     * @return array<string, array{attached: int, cited: int, hits: int, usual_pct: int, hit_pct: int, helped: int, hurt: int, no_effect: int}>
     */
    public static function records(array $rows, array $versions): array
    {
        $blank = ['attached' => 0, 'cited' => 0, 'hits' => 0, 'helped' => 0, 'hurt' => 0, 'no_effect' => 0, 'types' => []];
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
            unset($r['types']);
        }
        unset($r);

        return $out;
    }

    /** proven, failing, mixed or new (see the class comment). */
    public static function status(?array $record, Ai $config): string
    {
        return match (true) {
            $record === null || $record['cited'] < $config->insightsTrackMin                             => 'new',
            $record['helped'] > $record['hurt'] && $record['hit_pct'] >= $record['usual_pct']            => 'proven',
            $record['hurt'] > $record['helped'] && $record['hit_pct'] < $record['usual_pct']             => 'failing',
            default                                                                                      => 'mixed',
        };
    }

    /**
     * What an update starts from: the guidelines in use (G1, G2…) and proven ones from past versions to bring back
     * (P1, P2…). A failing guideline whose earlier wording was proven gets that wording back.
     *
     * @param list<array>         $current  the list in use
     * @param array<string,array> $versions every version, oldest first: ['list' => guidelines, 'manual' => edited by hand]
     *
     * @return array{entries: array<string, array>, reverted: list<array>, past: list<array>, blocked: list<array>}
     *         entries: id => ['g' => guideline, 'past' => bool]; past: the other past wordings with their results, most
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

        $entries = $reverted = $known = [];
        foreach (array_values($current) as $i => $g) {
            if ($status(self::key($g['text'])) === 'failing') {
                foreach ($g['was'] ?? [] as $old) {
                    $k = self::key($old);
                    if (isset($pool[$k]) && ! isset($removed[$k]) && $status($k) === 'proven') {
                        $reverted[] = ['from' => $g['text'], 'to' => $pool[$k]['text']];
                        $g          = self::remember($pool[$k], [$g['text'], ...$g['was']]);
                        break;
                    }
                }
            }
            $entries['G' . ($i + 1)] = ['g' => $g, 'past' => false];
            $known += array_fill_keys(array_map([self::class, 'key'], [$g['text'], ...($g['was'] ?? [])]), true);
        }

        $proven = array_filter($pool, static fn ($g, $k) => ! isset($known[$k]) && ! isset($removed[$k]) && $status((string) $k) === 'proven', ARRAY_FILTER_USE_BOTH);
        uksort($proven, static fn ($a, $b) => [$records[$b]['helped'] - $records[$b]['hurt'], $records[$b]['hit_pct']]
            <=> [$records[$a]['helped'] - $records[$a]['hurt'], $records[$a]['hit_pct']]);

        $n = 0;
        foreach ($proven as $g) {
            if ($n >= $config->insightsMaxRestored) {
                break;
            }
            if (! self::has($entries, $g)) {
                $entries['P' . ++$n] = ['g' => $g, 'past' => true];
            }
        }

        $used = array_fill_keys(array_map(static fn ($e) => self::key($e['g']['text']), $entries), true);
        $past = $blocked = [];
        foreach (array_diff_key($pool, $used) as $k => $g) {
            $k      = (string) $k;
            $past[] = ['text' => $g['text'], 'applies_to' => ReviewInsightsService::scopeLabel($g), 'status' => $status($k)]
                + (isset($removed[$k]) ? ['removed_by_admin' => true] : []) + (isset($records[$k]) ? ['record' => $records[$k]] : []);
            if (isset($removed[$k]) || $status($k) === 'failing') {
                $blocked[] = $g;
            }
        }
        usort($past, static fn ($a, $b) => ($b['record']['cited'] ?? 0) <=> ($a['record']['cited'] ?? 0));

        return ['entries' => $entries, 'reverted' => $reverted, 'past' => $past, 'blocked' => $blocked];
    }

    /**
     * Applies the AI's proposed changes to start()'s entries. Anything not mentioned is kept as it is.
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
        $log     = ['reverted' => $start['reverted'], 'refined' => [], 'merged' => [], 'restored' => [], 'added' => [], 'retired' => [], 'refused' => $refused];
        $str     = static fn ($v, int $max): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $done    = [];

        // Why a guideline in use may not be changed, or null when its record and the named reviews both say it should be
        $refuse = static function (string $id, array $c) use (&$entries, $status, $hurtIn): ?string {
            $state = $status($entries[$id]);
            $named = array_intersect(self::reviewIds($c), $hurtIn[self::key($entries[$id]['g']['text'])] ?? []);

            return match (true) {
                $state === 'proven'  => 'Locked: it is proven.',
                $state === 'new'     => 'Left alone: cited in too few races to judge.',
                $state !== 'failing' => 'Left alone: its record does not show that it fails.',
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
                    $refusal = $refuse($id, $c) ?? (self::listed($start['blocked'], $new) ? 'Not refined: that wording failed before, or an admin removed it.' : null);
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
