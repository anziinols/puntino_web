<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Bill Benter's two-stage win probability model (dev_guide/Benter-Model.md). Pure maths: no database or feed access.
 *
 * Stage one, the fundamental model: a conditional logit over the runners of each race on form, class, speed, barrier
 * and run style. Prices are deliberately left out. Stage two: a second conditional logit, fitted on races stage one
 * never saw, that blends ln(fundamental chance) and ln(market chance) with the weights alpha and beta.
 *
 * Races are split in time order: the oldest TRAIN share fits stage one, the next BLEND share fits stage two, and the
 * newest races are the holdout, used only to measure the model. The model counts as proven when its combined
 * chances predict the holdout clearly better than the market's own (per-race log-likelihood, PROVEN_T standard errors).
 */
final class BenterModel
{
    public const TRAIN     = 0.5;
    public const BLEND     = 0.25;
    public const MIN_RACES = 400;
    public const PROVEN_T  = 2.0;

    /** A runner is a value bet from this expected return up. */
    public const MIN_EDGE = 0.05;

    /** Share of the full Kelly stake to use. */
    public const KELLY = 0.25;

    /** Ridge penalty on stage one's standardised weights: keeps small samples from producing wild ones. */
    private const RIDGE = 2.0;

    /** Starts at chance level mixed into a trainer's or jockey's record, so a few lucky wins do not make a champion. */
    private const RECORD_PRIOR = 10;

    /** Beaten further than this counts the same: the runner was eased or in trouble. */
    private const MAX_BEHIND = 20.0;

    private const COMMON = [
        'last'      => 'Last start: finishing position',
        'wins'      => 'Win rate, last 5 starts',
        'places'    => 'Top-3 rate, last 5 starts',
        'starts'    => 'Experience (starts shown)',
        'first_up'  => 'First start or no form',
        'prize'     => 'Career prize money',
        'settle'    => 'Place in running (speed map, higher = nearer the lead)',
        'leader'    => 'Leader on the speed map',
        'trainer'   => 'Trainer: wins above chance, earlier saved races',
        'behind'    => 'Lengths behind the winner, earlier saved races',
    ];

    /**
     * Stage one's inputs for a race type: key => label.
     *
     * @return array<string, string>
     */
    public static function features(string $disc): array
    {
        if ($disc === 'G') {
            $boxes = [];
            for ($b = 1; $b <= 8; $b++) {
                $boxes["box{$b}"] = "Box {$b}";
            }

            return self::COMMON + ['best' => 'Best time'] + $boxes;
        }

        return self::COMMON + ['jockey' => 'Jockey or driver: wins above chance, earlier saved races'] + ($disc === 'T' ? ['kg' => 'Weight carried'] : []) + ['inside' => 'Inside barrier', 'wide' => 'Wide barrier'];
    }

    /**
     * Lengths behind the winner per runner (same keys), null when not known. The feed gives most margins that way, with
     * the winner's own being its winning margin; UK and Irish races, and any race whose margins shrink down the
     * field, give the gap to the runner in front instead. All zeros means the margins were not recorded.
     *
     * @param list<array> $runners starters with pos and mar
     */
    public static function behind(array $runners, string $country): array
    {
        $out = array_fill_keys(array_keys($runners), null);
        $m   = [];
        foreach ($runners as $i => $r) {
            if ((int) ($r['pos'] ?? 0) > 1 && isset($r['mar'])) {
                $m[$i] = [(int) $r['pos'], (float) $r['mar']];
            }
        }
        uasort($m, static fn ($a, $b) => $a[0] <=> $b[0]);
        while ($m !== [] && end($m)[1] <= 0) {
            array_pop($m); // zeros at the back of the field: not recorded
        }
        if ($m === []) {
            return $out;
        }

        $gaps = in_array(strtoupper($country), ['UK', 'GB', 'GBR', 'IRE', 'IRL'], true);
        $prev = 0.0;
        foreach ($m as [, $v]) {
            $gaps = $gaps || $v < $prev;
            $prev = $v;
        }
        $sum = 0.0;
        foreach ($m as $i => [, $v]) {
            $sum     = $gaps ? $sum + $v : $v;
            $out[$i] = $sum;
        }
        foreach ($runners as $i => $r) {
            if ((int) ($r['pos'] ?? 0) === 1) {
                $out[$i] = 0.0;
            }
        }

        return $out;
    }

    /**
     * Adds a resulted race to the records of its trainers, jockeys and runners.
     *
     * @param array $history 'trainer' and 'jockey': name => [wins above chance, starts]; 'runner': name => [lengths behind, races]
     */
    private static function remember(array &$history, array $runners, string $country): void
    {
        $winners = count(array_filter($runners, static fn ($r) => (int) ($r['pos'] ?? 0) === 1));
        if ($winners === 0) {
            return;
        }
        $behind = self::behind($runners, $country);
        foreach ($runners as $i => $r) {
            $above = ((int) ($r['pos'] ?? 0) === 1 ? 1 / $winners : 0) - 1 / count($runners);
            foreach (['trainer' => 'train', 'jockey' => 'jock'] as $who => $key) {
                if (($name = self::name($r[$key] ?? '')) !== '') {
                    [$sum, $starts]       = $history[$who][$name] ?? [0.0, 0];
                    $history[$who][$name] = [round($sum + $above, 4), $starts + 1];
                }
            }
            if ($behind[$i] !== null && ($name = self::name($r['name'] ?? '')) !== '') {
                [$sum, $races]           = $history['runner'][$name] ?? [0.0, 0];
                $history['runner'][$name] = [round($sum + min(self::MAX_BEHIND, $behind[$i]), 2), $races + 1];
            }
        }
    }

    private static function name(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /** One starter's raw inputs (ResearchRaceModel::starters() form); null = not known. */
    private static function inputs(array $r, string $disc, array $history): array
    {
        $record = static function (string $who, string $name) use ($history): float {
            [$sum, $starts] = $history[$who][self::name($name)] ?? [0.0, 0];

            return $sum / ($starts + self::RECORD_PRIOR);
        };
        $past   = $history['runner'][self::name($r['name'] ?? '')] ?? null;
        $form   = $r['form'] ?? [];
        $starts = (int) ($form['starts'] ?? 0);
        $flag   = static fn (bool $on) => $on ? 1.0 : 0.0;
        $x      = [
            'last'     => isset($form['last']) ? (float) min(8, $form['last']) : null,
            'wins'     => $starts > 0 ? $form['wins5'] / min(5, $starts) : null,
            'places'   => $starts > 0 ? $form['places5'] / min(5, $starts) : null,
            'starts'   => log(1 + $starts),
            'first_up' => $flag($starts === 0),
            'prize'    => isset($r['prize']) ? log(1 + max(0, (float) $r['prize'])) : null,
            'settle'   => isset($r['settle']) ? (float) $r['settle'] : null,
            'leader'   => isset($r['settle']) ? $flag(($r['style'] ?? '') === 'leader') : null,
            'trainer'  => $record('trainer', $r['train'] ?? ''),
            'behind'   => $past !== null ? $past[0] / $past[1] : null,
        ];
        if ($disc === 'G') {
            $x['best'] = ! empty($r['best']) ? (float) $r['best'] : null;
            for ($b = 1; $b <= 8; $b++) {
                $x["box{$b}"] = $flag((int) ($r['bar'] ?? 0) === $b);
            }

            return $x;
        }
        $x['jockey'] = $record('jockey', $r['jock'] ?? '');
        if ($disc === 'T') {
            $x['kg'] = ! empty($r['kg']) ? (float) $r['kg'] : null;
        }

        return $x + ['inside' => $flag(($r['place'] ?? '') === 'inside'), 'wide' => $flag(($r['place'] ?? '') === 'wide')];
    }

    /**
     * A race as a matrix: a row per starter, a column per input, each measured from the race's own average (only
     * differences within a race matter). An unknown input counts as average.
     *
     * @param array        $history records from earlier races (remember())
     * @param list<string> $columns features() keys, in the model's order
     *
     * @return list<list<float>>
     */
    public static function matrix(array $runners, string $disc, array $history, array $columns): array
    {
        $rows = array_map(static fn ($r) => self::inputs($r, $disc, $history), array_values($runners));
        $out  = array_fill(0, count($rows), []);
        foreach ($columns as $k) {
            $known = array_filter(array_column($rows, $k), static fn ($v) => $v !== null);
            $mean  = $known === [] ? 0.0 : array_sum($known) / count($known);
            foreach ($rows as $i => $row) {
                $out[$i][] = $row[$k] === null ? 0.0 : $row[$k] - $mean;
            }
        }

        return $out;
    }

    /** Scores to chances that add up to 1. */
    public static function softmax(array $scores): array
    {
        $max = max($scores);
        $e   = array_map(static fn ($s) => exp($s - $max), $scores);
        $sum = array_sum($e);

        return array_map(static fn ($v) => $v / $sum, $e);
    }

    /** Stage two: the blended chances from the fundamental and the market chances. */
    public static function combine(array $fundamental, array $market, float $alpha, float $beta): array
    {
        return self::softmax(array_map(static fn ($f, $m) => $alpha * log(max($f, 1e-9)) + $beta * log(max($m, 1e-9)), $fundamental, $market));
    }

    /** Expected return per $1 at decimal odds. */
    public static function ev(float $chance, float $odds): float
    {
        return $chance * $odds - 1;
    }

    /** Full Kelly stake as a fraction of the bankroll, 0 when there is no edge. */
    public static function kelly(float $chance, float $odds): float
    {
        return $odds > 1 ? max(0.0, self::ev($chance, $odds) / ($odds - 1)) : 0.0;
    }

    /**
     * Conditional logit by maximum likelihood (Newton's method), with a ridge penalty.
     *
     * @param list<array{x: list<list<float>>, y: list<float>}> $races x = a row per starter, y = share of the win (adds up to 1)
     *
     * @return list<float> a weight per column
     */
    public static function fit(array $races, float $ridge): array
    {
        $k     = count($races[0]['x'][0]);
        $beta  = array_fill(0, $k, 0.0);
        $value = self::objective($races, $beta, $ridge);

        for ($round = 0; $round < 30; $round++) {
            $grad = array_map(static fn ($b) => -$ridge * $b, $beta);
            $hess = array_fill(0, $k, array_fill(0, $k, 0.0));
            foreach ($races as $race) {
                $p    = self::softmax(self::scores($race['x'], $beta));
                $mean = array_fill(0, $k, 0.0);
                foreach ($race['x'] as $i => $x) {
                    foreach ($x as $a => $v) {
                        $mean[$a] += $p[$i] * $v;
                        $grad[$a] += $race['y'][$i] * $v;
                    }
                }
                foreach ($race['x'] as $i => $x) {
                    for ($a = 0; $a < $k; $a++) {
                        $pa = $p[$i] * ($x[$a] - $mean[$a]);
                        if ($pa === 0.0) {
                            continue;
                        }
                        for ($b = 0; $b <= $a; $b++) {
                            $hess[$a][$b] += $pa * ($x[$b] - $mean[$b]);
                        }
                    }
                }
                foreach ($mean as $a => $m) {
                    $grad[$a] -= $m;
                }
            }
            for ($a = 0; $a < $k; $a++) {
                $hess[$a][$a] += $ridge;
                for ($b = 0; $b < $a; $b++) {
                    $hess[$b][$a] = $hess[$a][$b];
                }
            }

            $step = self::solve($hess, $grad);
            for ($size = 1.0; $size > 1e-6; $size /= 2) {
                $next = array_map(static fn ($b, $s) => $b + $size * $s, $beta, $step);
                $v    = self::objective($races, $next, $ridge);
                if ($v >= $value) {
                    break;
                }
            }
            if ($size <= 1e-6) {
                break;
            }
            $gain  = $v - $value;
            $beta  = $next;
            $value = $v;
            if ($gain < 1e-7) {
                break;
            }
        }

        return $beta;
    }

    /**
     * Trains and measures the model on past races, oldest first.
     *
     * @param iterable<array{race_date: string, country?: ?string, runners: string}> $rows research_races rows
     *
     * @return array the model: what predict() needs plus how it did on the holdout
     */
    public static function train(iterable $rows, string $disc): array
    {
        $columns = array_keys(self::features($disc));
        $races   = $history = $today = [];
        $day     = null;
        foreach ($rows as $row) {
            // Records only ever hold races of earlier days, as they would when predicting
            if ($row['race_date'] !== $day) {
                foreach ($today as [$past, $country]) {
                    self::remember($history, $past, $country);
                }
                $today = [];
                $day   = $row['race_date'];
            }
            $runners = json_decode((string) $row['runners'], true) ?: [];
            $today[] = [$runners, (string) ($row['country'] ?? '')];
            $odds    = array_map(static fn ($r) => MarketOdds::odds($r['odds'] ?? null), $runners);
            $winners = count(array_filter($runners, static fn ($r) => (int) ($r['pos'] ?? 0) === 1));
            if (count($runners) < 3 || $winners === 0 || in_array(null, $odds, true)) {
                continue; // every starter needs a price, or the market's chances are not comparable
            }
            $races[] = [
                'date' => $row['race_date'],
                'x'    => self::matrix($runners, $disc, $history, $columns),
                'y'    => array_map(static fn ($r) => (int) ($r['pos'] ?? 0) === 1 ? 1 / $winners : 0.0, $runners),
                'odds' => $odds,
                'm'    => self::market($odds),
            ];
        }
        foreach ($today as [$past, $country]) {
            self::remember($history, $past, $country);
        }
        $n = count($races);
        if ($n < self::MIN_RACES) {
            throw new RuntimeException("Not enough races to train on: {$n} usable, at least " . self::MIN_RACES . ' needed. Update again as more races are run.');
        }

        $a       = (int) floor($n * self::TRAIN);
        $b       = $a + (int) floor($n * self::BLEND);
        $train   = array_slice($races, 0, $a);
        $blend   = array_slice($races, $a, $b - $a);
        $holdout = array_slice($races, $b);

        // Inputs on one scale, so the penalty treats them alike and the weights can be compared
        $scale = self::scale($train);
        $w     = self::fit(self::scaled($train, $scale), self::RIDGE);

        $stage2 = [];
        foreach (self::scaled($blend, $scale) as $race) {
            $f        = self::softmax(self::scores($race['x'], $w));
            $stage2[] = ['x' => array_map(static fn ($p, $m) => [log($p), log($m)], $f, $race['m']), 'y' => $race['y']];
        }
        [$alpha, $beta] = self::fit($stage2, 1e-6);

        return [
            'discipline' => $disc,
            'weights'    => array_combine($columns, $w),
            'scale'      => array_combine($columns, $scale),
            'history'    => $history,
            'alpha'      => $alpha,
            'beta'       => $beta,
            'races'      => ['all' => $n, 'train' => count($train), 'blend' => count($blend), 'holdout' => count($holdout)],
            'dates'      => ['first' => $races[0]['date'], 'last' => $races[$n - 1]['date'], 'holdout' => $holdout[0]['date']],
            'holdout'    => self::measure(self::scaled($holdout, $scale), $w, $alpha, $beta),
        ];
    }

    /**
     * Chances for one race. Market, combined, edge and stake are null when a starter has no price.
     *
     * @param list<array> $runners ResearchRaceModel::starters()
     *
     * @return list<array{n: string, name: string, odds: ?float, fundamental: float, market: ?float, combined: ?float, ev: ?float, stake: ?float}>
     */
    public static function predict(array $model, array $runners): array
    {
        if ($runners === []) {
            return [];
        }
        $x      = self::scaled([['x' => self::matrix($runners, $model['discipline'], $model['history'] ?? [], array_keys($model['weights']))]], array_values($model['scale']))[0]['x'];
        $f      = self::softmax(self::scores($x, array_values($model['weights'])));
        $odds   = array_map(static fn ($r) => MarketOdds::odds($r['odds'] ?? null), $runners);
        $priced = ! in_array(null, $odds, true);
        $m      = $priced ? self::market($odds) : null;
        $c      = $priced ? self::combine($f, $m, $model['alpha'], $model['beta']) : null;

        $out = [];
        foreach ($runners as $i => $r) {
            $out[] = [
                'n'           => (string) $r['n'],
                'name'        => (string) ($r['name'] ?? ''),
                'odds'        => $odds[$i],
                'fundamental' => $f[$i],
                'market'      => $m[$i] ?? null,
                'combined'    => $c[$i] ?? null,
                'ev'          => $priced ? self::ev($c[$i], $odds[$i]) : null,
                'stake'       => $priced ? (self::ev($c[$i], $odds[$i]) >= self::MIN_EDGE ? self::KELLY * self::kelly($c[$i], $odds[$i]) : 0.0) : null,
            ];
        }
        usort($out, static fn ($p, $q) => ($q['combined'] ?? $q['fundamental']) <=> ($p['combined'] ?? $p['fundamental']));

        return $out;
    }

    /** The holdout: how well each set of chances predicted it, and what betting the model's value would have returned. */
    private static function measure(array $races, array $w, float $alpha, float $beta): array
    {
        $sets  = ['fundamental', 'market', 'combined'];
        $sum   = array_fill_keys($sets, ['ll' => 0.0, 'top1' => 0.0, 'top2' => 0.0]);
        $even  = 0.0;
        $gains = [];
        $bets  = ['bets' => 0, 'wins' => 0, 'returned' => 0.0, 'bank' => 1.0];

        foreach ($races as $race) {
            $f  = self::softmax(self::scores($race['x'], $w));
            $p  = ['fundamental' => $f, 'market' => $race['m'], 'combined' => self::combine($f, $race['m'], $alpha, $beta)];
            $ll = [];
            foreach ($sets as $s) {
                $ll[$s] = array_sum(array_map(static fn ($y, $q) => $y * log($q), $race['y'], $p[$s]));
                arsort($p[$s]);
                $order = array_keys($p[$s]);
                $sum[$s]['ll']   += $ll[$s];
                $sum[$s]['top1'] += $race['y'][$order[0]] > 0 ? 1 : 0;
                $sum[$s]['top2'] += $race['y'][$order[0]] > 0 || $race['y'][$order[1]] > 0 ? 1 : 0;
            }
            $even    += -log(count($race['y']));
            $gains[] = $ll['combined'] - $ll['market'];

            // One bet a race at most: the best expected return, when it is big enough
            $ev = [];
            foreach ($p['combined'] as $i => $q) {
                $ev[$i] = self::ev($q, $race['odds'][$i]);
            }
            arsort($ev);
            $i = array_key_first($ev);
            if ($ev[$i] >= self::MIN_EDGE) {
                $stake = self::KELLY * self::kelly($p['combined'][$i], $race['odds'][$i]);
                $back  = $race['y'][$i] * $race['odds'][$i]; // a dead heat pays its share
                $bets['bets']++;
                $bets['wins']     += $race['y'][$i] > 0 ? 1 : 0;
                $bets['returned'] += $back;
                $bets['bank']     *= 1 + $stake * ($back - 1);
            }
        }

        $n    = count($races);
        $mean = array_sum($gains) / $n;
        $var  = array_sum(array_map(static fn ($g) => ($g - $mean) ** 2, $gains)) / max(1, $n - 1);
        $t    = $var > 0 ? $mean / sqrt($var / $n) : 0.0;
        $out  = [];
        foreach ($sets as $s) {
            $out[$s] = [
                'r2'   => 1 - $sum[$s]['ll'] / $even, // share of the uncertainty explained, against equal chances
                'top1' => $sum[$s]['top1'] / $n,
                'top2' => $sum[$s]['top2'] / $n,
            ];
        }

        return $out + [
            't'      => $t,
            'proven' => $t >= self::PROVEN_T,
            'bets'   => $bets['bets'],
            'won'    => $bets['wins'],
            'roi'    => $bets['bets'] > 0 ? $bets['returned'] / $bets['bets'] - 1 : null,
            'bank'   => $bets['bank'] - 1,
        ];
    }

    /** Win chances the prices imply, the bookmaker's margin removed. */
    private static function market(array $odds): array
    {
        $implied = array_map(static fn ($o) => 1 / $o, $odds);
        $book    = array_sum($implied);

        return array_map(static fn ($v) => $v / $book, $implied);
    }

    private static function scores(array $x, array $w): array
    {
        $out = [];
        foreach ($x as $row) {
            $s = 0.0;
            foreach ($row as $k => $v) {
                $s += $v * $w[$k];
            }
            $out[] = $s;
        }

        return $out;
    }

    private static function objective(array $races, array $w, float $ridge): float
    {
        $sum = 0.0;
        foreach ($races as $race) {
            $s   = self::scores($race['x'], $w);
            $max = max($s);
            $log = $max + log(array_sum(array_map(static fn ($v) => exp($v - $max), $s)));
            foreach ($s as $i => $v) {
                $sum += $race['y'][$i] * ($v - $log);
            }
        }

        return $sum - $ridge / 2 * array_sum(array_map(static fn ($b) => $b * $b, $w));
    }

    /** Typical within-race spread of each input (1 when it never varies). */
    private static function scale(array $races): array
    {
        $sq = array_fill(0, count($races[0]['x'][0]), 0.0);
        $n  = 0;
        foreach ($races as $race) {
            foreach ($race['x'] as $row) {
                $n++;
                foreach ($row as $k => $v) {
                    $sq[$k] += $v * $v;
                }
            }
        }

        return array_map(static fn ($s) => $s > 1e-12 ? sqrt($s / $n) : 1.0, $sq);
    }

    private static function scaled(array $races, array $scale): array
    {
        foreach ($races as &$race) {
            foreach ($race['x'] as &$row) {
                foreach ($row as $k => $v) {
                    $row[$k] = $v / $scale[$k];
                }
            }
            unset($row);
        }
        unset($race);

        return $races;
    }

    /** Solves A·x = b (Gaussian elimination with pivoting). */
    private static function solve(array $a, array $b): array
    {
        $n = count($b);
        for ($c = 0; $c < $n; $c++) {
            $pivot = $c;
            for ($r = $c + 1; $r < $n; $r++) {
                if (abs($a[$r][$c]) > abs($a[$pivot][$c])) {
                    $pivot = $r;
                }
            }
            if (abs($a[$pivot][$c]) < 1e-12) {
                throw new RuntimeException('The model could not be fitted to these races.');
            }
            [$a[$c], $a[$pivot]] = [$a[$pivot], $a[$c]];
            [$b[$c], $b[$pivot]] = [$b[$pivot], $b[$c]];
            for ($r = $c + 1; $r < $n; $r++) {
                $f = $a[$r][$c] / $a[$c][$c];
                for ($k = $c; $k < $n; $k++) {
                    $a[$r][$k] -= $f * $a[$c][$k];
                }
                $b[$r] -= $f * $b[$c];
            }
        }
        $x = array_fill(0, $n, 0.0);
        for ($r = $n - 1; $r >= 0; $r--) {
            $s = $b[$r];
            for ($k = $r + 1; $k < $n; $k++) {
                $s -= $a[$r][$k] * $x[$k];
            }
            $x[$r] = $s / $a[$r][$r];
        }

        return $x;
    }
}
