<?php

namespace App\Libraries;

/**
 * The variables: every sign in the pre-jump data that the race analysis checks for each runner, worked out here (never by
 * the AI) and always against the rest of the field. A runner has a variable or it has not, so each one can be counted
 * over past races and compared with what the odds expected (VariableStats): that shows what the market did not see.
 *
 * To add one: a line in ALL and a rule in forField(). Old races are measured with it at once (race_facts).
 */
class VariableCatalog
{
    public const GROUPS = [
        'overlooked' => ['Overlooked by the price', 'Good signs on a runner the market does not have in its first 3, or bad signs on the favourite. The most direct test of what the market did not see.'],
        'form'       => ['Recent form', 'From the form string, newest run last.'],
        'speed'      => ['Speed', 'Best times over the distance. The feed has them for greyhounds only.'],
        'pace'       => ['Pace and run style', 'From the speed map.'],
        'draw'       => ['Draw', 'Barrier or box. Not harness: its second row makes the number say little.'],
        'class'      => ['Class', 'Prize money won, compared with the field.'],
        'weight'     => ['Weight', 'Thoroughbreds only.'],
        'people'     => ['Jockey and trainer', 'Rates over at least 20 rides.'],
        'runner'     => ['The runner', 'Age, sex and the feed\'s own flags and tips.'],
        'market'     => ['Market', 'The price itself and how it moved: shows whether the odds are wrong about a whole kind of runner.'],
    ];

    /** key => [group, label, what it means exactly, race types] */
    public const ALL = [
        'form_overlooked'   => ['overlooked', 'In form, but not in the first 3 prices', '2+ wins in its last 5 starts, 4th in the market or longer', 'TGH'],
        'last_win_overlooked' => ['overlooked', 'Won last start, but not in the first 3 prices', 'Won its last start, 4th in the market or longer', 'TGH'],
        'time_overlooked'   => ['overlooked', 'Fast, but not in the first 3 prices', 'Best time in the fastest third of the field, 4th in the market or longer', 'G'],
        'class_overlooked'  => ['overlooked', 'High earner, but not in the first 3 prices', 'Prize money in the top third of the field, 4th in the market or longer', 'TGH'],
        'leader_overlooked' => ['overlooked', 'Likely leader, but not in the first 3 prices', 'Leader on the speed map, 4th in the market or longer', 'TGH'],
        'tip_overlooked'    => ['overlooked', 'Tipped by the feed, but not in the first 3 prices', 'First or second in the feed\'s own tips, 4th in the market or longer', 'TGH'],
        'many_signs_overlooked' => ['overlooked', '3+ good signs, but not in the first 3 prices', 'At least 3 different good signs (form, speed, class, pace, draw, jockey, feed tip), 4th in the market or longer', 'TGH'],
        'favourite_doubts'  => ['overlooked', 'Favourite with 2+ bad signs', 'Shortest price, but at least 2 of: poor form, slow, wide draw, low earner, cold jockey, contested lead', 'TGH'],
        'favourite_no_signs' => ['overlooked', 'Favourite without a good sign', 'Shortest price, but none of the good signs above', 'TGH'],

        'last_win'      => ['form', 'Won its last start', 'Last placing is 1', 'TGH'],
        'last_place'    => ['form', '2nd or 3rd last start', 'Last placing is 2 or 3', 'TGH'],
        'last_poor'     => ['form', '6th or worse last start', 'Last placing is 6 or higher', 'TGH'],
        'in_form'       => ['form', '2+ wins in its last 5', 'At least 2 wins in the last 5 starts', 'TGH'],
        'placer'        => ['form', 'Places often, seldom wins', '3+ top-3 finishes in its last 5 starts, but at most 1 win', 'TGH'],
        'no_place'      => ['form', 'No top-3 finish in its last 5', '3 or more starts on record and none of the last 5 in the first 3', 'TGH'],
        'improving'     => ['form', 'Improving', 'Each of its last 3 placings better than the one before', 'TGH'],
        'declining'     => ['form', 'Getting worse', 'Each of its last 3 placings worse than the one before', 'TGH'],
        'unraced'       => ['form', 'First start or no form', 'No placings on record', 'TGH'],
        'resuming'      => ['form', 'First run back from a spell', 'The form string ends in x', 'TGH'],
        'second_up'     => ['form', 'Second run back from a spell', 'One run since the last x', 'TGH'],

        'fastest'       => ['speed', 'Fastest best time', 'The fastest best time in the field, alone or shared', 'G'],
        'fastest_clear' => ['speed', 'Fastest by 0.15s or more', 'Best time at least 0.15s quicker than any other', 'G'],
        'fast_third'    => ['speed', 'Among the fastest third', 'Best time in the fastest third of the field', 'G'],
        'slow_third'    => ['speed', 'Among the slowest third', 'Best time in the slowest third of the field', 'G'],

        'leader'        => ['pace', 'Likely leader', 'Leader on the speed map', 'TGH'],
        'lone_leader'   => ['pace', 'The only likely leader', 'The only runner mapped to lead', 'TGH'],
        'crowded_lead'  => ['pace', 'One of 3+ likely leaders', 'Mapped to lead together with at least 2 others', 'TGH'],
        'on_pace'       => ['pace', 'Races on the pace', 'On pace on the speed map, just behind the leaders', 'TGH'],
        'backmarker'    => ['pace', 'Settles at the back', 'Off midfield or backmarker on the speed map', 'TGH'],
        'closer_fast_pace' => ['pace', 'Settles at the back, with 3+ leaders', 'Behind midfield in a race where the lead is contested', 'TGH'],

        'inside'        => ['draw', 'Drawn in the 2 inside places', 'One of the 2 lowest barriers or boxes, field of 6 or more', 'TG'],
        'wide'          => ['draw', 'Drawn in the 2 widest places', 'One of the 2 highest barriers or boxes, field of 6 or more', 'TG'],
        'leader_inside' => ['draw', 'Likely leader drawn inside', 'Leader or on pace, and one of the 2 inside places', 'TG'],
        'leader_wide'   => ['draw', 'Likely leader drawn wide', 'Leader or on pace, and one of the 2 widest places', 'TG'],
        'room_inside'   => ['draw', 'Empty box on its inside', 'The box inside it is empty after a scratching', 'G'],

        'top_earner'    => ['class', 'Top third on prize money', 'Prize money in the top third of the field', 'TGH'],
        'low_earner'    => ['class', 'Bottom third on prize money', 'Prize money in the bottom third of the field', 'TGH'],

        'top_weight'    => ['weight', 'Top weight', 'Carries the most, alone or shared by two', 'T'],
        'light_weight'  => ['weight', '1.5kg+ lighter than average', 'At least 1.5kg under the field average', 'T'],

        'jockey_hot'    => ['people', 'Jockey wins more than the others', 'Win rate over the last 50 rides 5+ points above the field average', 'T'],
        'jockey_cold'   => ['people', 'Jockey wins less than the others', 'Win rate over the last 50 rides 5+ points below the field average', 'T'],
        'jockey_trainer' => ['people', 'Strong jockey and trainer pair', 'The jockey wins 20% or more for this trainer', 'T'],
        'stablemates'   => ['people', 'Trainer has 2+ runners in the race', 'Another runner has the same trainer', 'TGH'],

        'youngest'      => ['runner', 'Youngest of the field', 'Younger than every other runner', 'TGH'],
        'older'         => ['runner', 'Older runner', '7 or older (greyhounds: 4 or older)', 'TGH'],
        'female'        => ['runner', 'Female against males', 'Filly, mare or bitch in a mixed field', 'TGH'],
        'flag_good'     => ['runner', 'Good flag from the feed', 'A form indicator such as "Distance Specialist"', 'TGH'],
        'flag_bad'      => ['runner', 'Bad flag from the feed', 'A form indicator marked negative', 'TGH'],
        'feed_tip'      => ['runner', 'The feed\'s first tip', 'First in the feed\'s own tips for the race', 'TGH'],

        'favourite'     => ['market', 'Favourite', 'The shortest price, alone or shared', 'TGH'],
        'fancied'       => ['market', '2nd or 3rd in the market', 'The second or third shortest price', 'TGH'],
        'outsider'      => ['market', 'Outsider, $15 or more', 'A price of $15 or longer', 'TGH'],
        'firmed'        => ['market', 'Firmed 10% or more', 'The price fell at least 10% since it opened', 'TGH'],
        'drifted'       => ['market', 'Drifted 10% or more', 'The price rose at least 10% since it opened', 'TGH'],
        'firmed_hard'   => ['market', 'Firmed 25% or more', 'The price fell at least 25% since it opened', 'TGH'],
        'drifted_hard'  => ['market', 'Drifted 30% or more', 'The price rose at least 30% since it opened', 'TGH'],
        'market_mover'  => ['market', 'Marked as a market mover', 'The feed calls it a market mover', 'TGH'],
    ];

    /** Different kinds of good and bad signs, for the "overlooked" group (one per kind, so the same thing never counts twice). */
    private const GOOD = [['in_form', 'last_win'], ['fast_third'], ['top_earner'], ['leader', 'on_pace'], ['inside'], ['jockey_hot', 'jockey_trainer'], ['feed_tip'], ['flag_good']];
    private const BAD  = [['last_poor', 'no_place'], ['slow_third'], ['wide'], ['low_earner'], ['jockey_cold'], ['crowded_lead'], ['flag_bad']];

    /** Variables that need a price: left out for a race without odds. */
    public static function needsOdds(string $key): bool
    {
        return in_array(self::ALL[$key][0] ?? '', ['market', 'overlooked'], true);
    }

    /** @return array<string, array> ALL for one race type ('' = every type) */
    public static function forType(string $type): array
    {
        return array_filter(self::ALL, static fn ($v) => $type === '' || str_contains($v[3], $type));
    }

    /**
     * The variables each runner has: runner number => keys, in the order of ALL. $race as from the feed or race_facts.
     *
     * @return array<string, list<string>>
     */
    public static function forField(array $race): array
    {
        $type  = (string) ($race['discipline'] ?? '');
        $field = [];
        foreach ($race['runners'] ?? [] as $r) {
            if (empty($r['scratched']) && isset($r['number'])) {
                $field[(string) $r['number']] = $r;
            }
        }
        $n   = count($field);
        $has = array_map(static fn () => [], $field);
        if ($n < 3) {
            return $has;
        }

        $set    = static function (string|int $k, string $key, bool $on = true) use (&$has): void {
            if ($on) {
                $has[$k][$key] = true;
            }
        };
        $detail = static fn (string $pattern): array => array_filter(array_map(static function ($r) use ($pattern) {
            foreach ($r['details'] ?? [] as $d) {
                if (is_string($d) && preg_match($pattern, $d, $m)) {
                    return $m;
                }
            }

            return null;
        }, $field));
        $third  = max(1, (int) floor($n / 3));

        // ---- Form
        foreach ($field as $k => $r) {
            $raw    = strtolower(trim((string) ($r['form'] ?? '')));
            $f      = RaceProfiler::form($raw);
            $places = array_map(static fn ($d) => $d === '0' ? 10 : (int) $d, str_split((string) preg_replace('/\D/', '', $raw) ?: '0'));
            [$a, $b, $c] = array_pad(array_slice($places, -3), -3, null);
            $set($k, 'last_win', $f['last'] === 1);
            $set($k, 'last_place', in_array($f['last'], [2, 3], true));
            $set($k, 'last_poor', $f['last'] !== null && $f['last'] >= 6);
            $set($k, 'in_form', $f['wins5'] >= 2);
            $set($k, 'placer', $f['places5'] >= 3 && $f['wins5'] <= 1);
            $set($k, 'no_place', $f['starts'] >= 3 && $f['places5'] === 0);
            $set($k, 'improving', $f['starts'] >= 3 && $a > $b && $b > $c);
            $set($k, 'declining', $f['starts'] >= 3 && $a < $b && $b < $c);
            $set($k, 'unraced', $f['starts'] === 0);
            $set($k, 'resuming', $f['starts'] > 0 && str_ends_with($raw, 'x'));
            $set($k, 'second_up', (bool) preg_match('/\dx\d$/', $raw));
        }

        // ---- Speed
        $times = array_filter(array_map(static fn ($m) => (float) $m[1], $detail('/^Best time:\s*([\d.]+)s/i')));
        if ($type === 'G' && count($times) >= 3) {
            $ranks  = RaceProfiler::ranks($times, true);
            $sorted = array_values($times);
            sort($sorted);
            foreach ($times as $k => $t) {
                $set($k, 'fastest', $ranks[$k] === 1);
                $set($k, 'fastest_clear', $ranks[$k] === 1 && $sorted[1] - $t >= 0.1499);
                $set($k, 'fast_third', $ranks[$k] <= $third);
                $set($k, 'slow_third', $ranks[$k] > count($times) - $third);
            }
        }

        // ---- Pace
        $styles = array_map(static fn ($m) => RaceProfiler::styleTrait(strtolower(trim($m[1]))), $detail('/^Speed map:\s*(.+)$/i'));
        $leads  = count(array_keys($styles, 'led', true));
        foreach ($styles as $k => $style) {
            $set($k, 'leader', $style === 'led');
            $set($k, 'lone_leader', $style === 'led' && $leads === 1);
            $set($k, 'crowded_lead', $style === 'led' && $leads >= 3);
            $set($k, 'on_pace', $style === 'on_pace');
            $set($k, 'backmarker', $style === 'back');
            $set($k, 'closer_fast_pace', $style === 'back' && $leads >= 3);
        }

        // ---- Draw
        $draws = array_filter(array_map(static fn ($r) => (int) ($r['barrier'] ?? 0), $field));
        if ($type !== 'H' && $n >= 6 && count($draws) === $n) {
            foreach (RaceProfiler::ranks(array_map('floatval', $draws), true) as $k => $rank) {
                $front = isset($has[$k]['leader']) || isset($has[$k]['on_pace']);
                $set($k, 'inside', $rank <= 2);
                $set($k, 'wide', $rank > $n - 2);
                $set($k, 'leader_inside', $front && $rank <= 2);
                $set($k, 'leader_wide', $front && $rank > $n - 2);
            }
        }
        foreach (RaceAnalysisService::drawSpace($race) as $k => $text) {
            $set($k, 'room_inside', isset($field[$k]) && str_contains($text, 'on its inside'));
        }

        // ---- Class
        $prizes = array_map(static fn ($m) => (float) str_replace(',', '', $m[1]), $detail('/^Prize money:\s*\$([\d,]+)/i'));
        if (count($prizes) >= 3 && count(array_unique($prizes)) > 1) {
            foreach (RaceProfiler::ranks($prizes, false) as $k => $rank) {
                $set($k, 'top_earner', $rank <= $third);
                $set($k, 'low_earner', $rank > count($prizes) - $third);
            }
        }

        // ---- Weight
        $weights = array_filter(array_map(static fn ($r) => (float) ($r['weight'] ?? 0), $field));
        if ($type === 'T' && count($weights) >= 3 && count(array_unique(array_map('strval', $weights))) > 1) {
            $top = array_keys(array_filter($weights, static fn ($w) => $w >= max($weights) - 0.01));
            $avg = array_sum($weights) / count($weights);
            foreach ($weights as $k => $w) {
                $set($k, 'top_weight', count($top) <= 2 && in_array($k, $top, true));
                $set($k, 'light_weight', $avg - $w >= 1.5);
            }
        }

        // ---- Jockey and trainer
        $rates = array_map(static fn ($m) => (int) $m[2] / (int) $m[1] * 100,
            array_filter($detail('/^Jockey last 50 starts[^:]*(?::[^:]*?\))?:\s*(\d+):(\d+)-/i'), static fn ($m) => (int) $m[1] >= 20));
        if (count($rates) >= 3) {
            $avg = array_sum($rates) / count($rates);
            foreach ($rates as $k => $rate) {
                $set($k, 'jockey_hot', $rate - $avg >= 5);
                $set($k, 'jockey_cold', $avg - $rate >= 5);
            }
        }
        foreach ($detail('/^Jockey with this trainer[^:]*(?::[^:]*?\))?:\s*(\d+):(\d+)-/i') as $k => $m) {
            $set($k, 'jockey_trainer', (int) $m[1] >= 20 && (int) $m[2] / (int) $m[1] >= 0.2);
        }
        $trainers = array_count_values(array_filter(array_map(static fn ($r) => mb_strtolower(trim((string) ($r['trainer'] ?? ''))), $field)));

        // ---- The runner
        $ages    = array_filter(array_map(static fn ($r) => (int) ($r['age'] ?? 0), $field));
        $young   = count($ages) === $n ? array_keys($ages, min($ages), true) : [];
        $females = array_filter($field, static fn ($r) => in_array(strtoupper((string) ($r['sex'] ?? '')), ['F', 'M', 'B'], true));
        $mixed   = $females !== [] && count($females) < $n;
        $tips    = [];
        foreach ($race['info'] ?? [] as $line) {
            if (is_string($line) && preg_match('/^Tips:\s*([\d-]+)/', $line, $m)) {
                $tips = explode('-', $m[1]);
            }
        }
        foreach ($field as $k => $r) {
            $k = (string) $k;
            $set($k, 'stablemates', ($trainers[mb_strtolower(trim((string) ($r['trainer'] ?? '')))] ?? 0) >= 2);
            $set($k, 'youngest', count($young) === 1 && (string) $young[0] === $k);
            $set($k, 'older', ($ages[$k] ?? 0) >= ($type === 'G' ? 4 : 7));
            $set($k, 'female', $mixed && isset($females[$k]));
            $set($k, 'feed_tip', ($tips[0] ?? '') === $k);
        }
        foreach ($detail('/^Form indicators:\s*(.+)$/i') as $k => $m) {
            foreach (explode(', ', $m[1]) as $flag) {
                $set($k, str_ends_with($flag, '(negative)') ? 'flag_bad' : 'flag_good');
            }
        }

        // ---- Market: only when enough of the field is priced
        $market = MarketOdds::chances(array_values($field));
        if ($market !== null) {
            $odds = array_filter(array_map(static fn ($r) => MarketOdds::odds($r['odds'] ?? null), $field));
            foreach (RaceProfiler::ranks($odds, true) as $k => $rank) {
                $set($k, 'favourite', $rank === 1);
                $set($k, 'fancied', $rank === 2 || $rank === 3);
                $set($k, 'outsider', $odds[$k] >= 15);

                $good = count(array_filter(self::GOOD, static fn ($kind) => array_intersect_key($has[$k], array_flip($kind)) !== []));
                $bad  = count(array_filter(self::BAD, static fn ($kind) => array_intersect_key($has[$k], array_flip($kind)) !== []));
                $long = $rank >= 4;
                $set($k, 'form_overlooked', $long && isset($has[$k]['in_form']));
                $set($k, 'last_win_overlooked', $long && isset($has[$k]['last_win']));
                $set($k, 'time_overlooked', $long && isset($has[$k]['fast_third']));
                $set($k, 'class_overlooked', $long && isset($has[$k]['top_earner']));
                $set($k, 'leader_overlooked', $long && isset($has[$k]['leader']));
                $set($k, 'tip_overlooked', $long && in_array((string) $k, array_slice($tips, 0, 2), true));
                $set($k, 'many_signs_overlooked', $long && $good >= 3);
                $set($k, 'favourite_doubts', $rank === 1 && $bad >= 2);
                $set($k, 'favourite_no_signs', $rank === 1 && $good === 0);
            }
            foreach ($detail('/^Price moves: opened \$([\d.]+), now \$([\d.]+)(.*)$/i') as $k => $m) {
                if ((float) $m[1] > 1 && (float) $m[2] > 1) {
                    $change = (float) $m[2] / (float) $m[1] - 1;
                    $set($k, 'firmed', $change <= -0.1);
                    $set($k, 'firmed_hard', $change <= -0.25);
                    $set($k, 'drifted', $change >= 0.1);
                    $set($k, 'drifted_hard', $change >= 0.3);
                    $set($k, 'market_mover', str_contains($m[3], 'market mover'));
                }
            }
        }

        $known = self::forType($type);

        return array_map(static fn ($keys) => array_keys(array_intersect_key($known, $keys)), $has);
    }
}
