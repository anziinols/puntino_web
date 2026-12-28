<?php

namespace App\Libraries;

/**
 * Advantages and risks that can be measured, worked out from the race data instead of by the AI: speed, form counts,
 * win rates, weights, price moves, each compared with the rest of the field.
 *
 * The AI gets them with the race (forField()), and apply() makes sure that every point shown has a figure: the AI's own
 * points stay only when they have one that is in the data, and these fill the gaps.
 */
class MeasuredPoints
{
    public const MAX = 3; // points shown per side

    /** 24.39, 12 or 12,500 (but "7,5,4,4" is four placings) */
    private const FIGURE = '/\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?/';

    /** What a point is about, so the same thing is not said twice. Order = importance. */
    private const TOPICS = [
        'time'     => '/\btimes?\b|km\/h|\bfast|\bslow|\d\ds\b/i',
        'form'     => '/^(?!.*\b(?:jockey|rider?s?|driver)).*(?:\bstarts?\b|\bform\b|\bwins?\b|\bwon\b|\bplac)/i',
        'jockey'   => '/\bjockey|\brider?s?\b|\bdriver/i',
        'price'    => '/\bfirm|\bdrift|\bprice|\bodds\b|\bopen|\$\d+(?:\.\d+)?\b(?!,)/i',
        'weight'   => '/\d\s*kg\b|\bweight/i',
        'pace'     => '/\bmap\b|\blead|\bpace\b/i',
        'draw'     => '/\bbox\b|\bbarrier|\bdraw/i',
        'prize'    => '/\bprize|\bearn/i',
    ];

    /**
     * Every runner that is not scratched: runner number => its measured points, the most important first.
     *
     * @return array<string, array{advantages: array<string, string>, risks: array<string, string>}> points by topic
     */
    public static function forField(array $race): array
    {
        $field = [];
        foreach ($race['runners'] ?? [] as $r) {
            if (empty($r['scratched']) && isset($r['number'])) {
                $field[(string) $r['number']] = $r;
            }
        }
        $out = array_map(static fn () => ['advantages' => [], 'risks' => []], $field);
        $n   = count($field);
        if ($n < 3) {
            return $out;
        }

        $detail = static function (string $pattern) use ($field): array {
            return array_map(static function ($r) use ($pattern) {
                foreach ($r['details'] ?? [] as $d) {
                    if (is_string($d) && preg_match($pattern, $d, $m)) {
                        return $m;
                    }
                }

                return null;
            }, $field);
        };
        $add = static function (string|int $number, bool $good, string $topic, string $text) use (&$out): void {
            $out[$number][$good ? 'advantages' : 'risks'][$topic] ??= $text;
        };
        // Best third / worst third of the field
        $third = max(1, (int) floor($n / 3));

        // Best time, with the average speed over this distance
        $times = array_filter(array_map(static fn ($m) => $m ? (float) $m[1] : null, $detail('/^Best time:\s*([\d.]+)s/i')));
        if (count($times) >= 3) {
            $ranks  = self::ranks($times, true);
            $sorted = array_values($times);
            sort($sorted);
            foreach ($times as $k => $t) {
                $kmh  = $t > 0 ? (float) ($race['distance'] ?? 0) / $t * 3.6 : 0;
                $text = 'Best time ' . number_format($t, 2) . 's' . ($kmh >= 40 && $kmh <= 80 ? sprintf(' (%.1f km/h)', $kmh) : '') . ': ';
                $of   = ' of ' . count($times);
                if ($ranks[$k] === 1 && $sorted[1] > $t) {
                    $add($k, true, 'time', $text . 'fastest' . $of . sprintf(', %.2fs quicker than the next', $sorted[1] - $t));
                } elseif ($ranks[$k] <= $third) {
                    $add($k, true, 'time', $text . ($ranks[$k] === 1 ? 'equal fastest' : self::nth($ranks[$k]) . ' fastest') . $of
                        . ($ranks[$k] > 1 ? sprintf(', %.2fs behind the fastest', $t - $sorted[0]) : ''));
                } elseif ($ranks[$k] > count($times) - $third) {
                    $add($k, false, 'time', $text . self::nth($ranks[$k]) . $of . sprintf(', %.2fs slower than the fastest', $t - $sorted[0]));
                }
            }
        }

        // Recent form: placings in the last 5 starts and the last start
        foreach ($field as $k => $r) {
            $f    = self::form((string) ($r['form'] ?? ''));
            $runs = min(5, $f['starts']);
            if ($runs === 0) {
                continue;
            }
            $last = $f['last'] >= 10 ? '10th or worse' : self::nth($f['last']);
            $text = "Top 3 in {$f['places5']} of the last {$runs} starts ({$f['wins5']} " . ($f['wins5'] === 1 ? 'win' : 'wins') . "), {$last} last start";
            if ($runs === 1) {
                $text = "Finished {$last} in its only recorded start";
            }
            if ($runs >= 3 && $f['places5'] / $runs >= 0.6) {
                $add($k, true, 'form', $text);
            } elseif ($runs >= 3 && $f['places5'] / $runs <= 0.2) {
                $add($k, false, 'form', $text);
            } elseif ($f['last'] === 1) {
                $add($k, true, 'form', $text);
            } elseif ($f['last'] >= 7) {
                $add($k, false, 'form', $text);
            }
        }

        // Jockey's win rate over the last 50 rides, against the other jockeys in the race
        $rides = array_filter($detail('/^Jockey last 50 starts[^:]*(?::[^:]*?\))?:\s*(\d+):(\d+)-/i'), static fn ($m) => $m && (int) $m[1] >= 20);
        if (count($rides) >= 3) {
            $rates = array_map(static fn ($m) => (int) $m[2] / (int) $m[1] * 100, $rides);
            $avg   = array_sum($rates) / count($rates);
            foreach ($rates as $k => $rate) {
                if (abs($rate - $avg) >= 5) {
                    $add($k, $rate > $avg, 'jockey', sprintf('Jockey won %d of the last %d rides (%.0f%%), field average %.0f%%', $rides[$k][2], $rides[$k][1], $rate, $avg));
                }
            }
        }

        // Price move since the market opened
        foreach ($detail('/^Price moves: opened \$([\d.]+), now \$([\d.]+)/i') as $k => $m) {
            if (! $m || (float) $m[1] <= 1 || (float) $m[2] <= 1) {
                continue;
            }
            $change = ((float) $m[2] / (float) $m[1] - 1) * 100;
            if (abs($change) >= 10) {
                $add($k, $change < 0, 'price', sprintf('Price %s %.0f%%, from $%s to $%s', $change < 0 ? 'firmed' : 'drifted', abs($change), $m[1], $m[2]));
            }
        }

        // Weight carried against the field average
        $weights = array_filter(array_map(static fn ($r) => (float) ($r['weight'] ?? 0), $field));
        if (count($weights) >= 3) {
            $avg = array_sum($weights) / count($weights);
            foreach ($weights as $k => $w) {
                if (abs($w - $avg) >= 1.5) {
                    $add($k, $w < $avg, 'weight', sprintf('Carries %skg, %.1fkg %s than the field average', round($w, 1), abs($w - $avg), $w < $avg ? 'less' : 'more'));
                }
            }
        }

        // Pace: how many runners share the lead on the speed map
        $leaders = array_keys(array_filter($detail('/^Speed map:\s*Leader$/i')));
        foreach ($leaders as $k) {
            if (count($leaders) === 1) {
                $add($k, true, 'pace', "The only 1 of {$n} runners mapped to lead");
            } elseif (count($leaders) >= 3) {
                $add($k, false, 'pace', count($leaders) . " of {$n} runners mapped to lead: contested pace");
            }
        }

        // Draw. Not harness: its second row makes the number say little about how wide a runner starts
        $draws = array_filter(array_map(static fn ($r) => (int) ($r['barrier'] ?? 0), $field));
        if (($race['discipline'] ?? '') !== 'H' && $n >= 6 && count($draws) === $n) {
            $word  = ($race['discipline'] ?? '') === 'G' ? 'Box' : 'Barrier';
            $ranks = self::ranks(array_map('floatval', $draws), true);
            foreach ($draws as $k => $draw) {
                if ($ranks[$k] <= 2) {
                    $add($k, true, 'draw', "{$word} {$draw}: " . ($ranks[$k] === 1 ? 'the innermost' : '2nd from the inside') . " of {$n} runners");
                } elseif ($ranks[$k] > $n - 2) {
                    $add($k, false, 'draw', "{$word} {$draw}: " . ($ranks[$k] === $n ? 'the widest' : '2nd widest') . " of {$n} runners");
                }
            }
        }

        // Prize money: the class it has raced in
        $prizes = array_filter(array_map(static fn ($m) => $m ? (float) str_replace(',', '', $m[1]) : null, $detail('/^Prize money:\s*\$([\d,]+)/i')));
        if (count($prizes) >= 3) {
            foreach (self::ranks($prizes, false) as $k => $rank) {
                $text = 'Prize money $' . number_format($prizes[$k]) . ': ';
                if ($rank <= $third) {
                    $add($k, true, 'prize', $text . ($rank === 1 ? 'highest' : self::nth($rank) . ' highest') . ' of ' . count($prizes));
                } elseif ($rank > count($prizes) - $third) {
                    $add($k, false, 'prize', $text . self::nth($rank) . ' of ' . count($prizes));
                }
            }
        }

        $order = array_flip(array_keys(self::TOPICS));
        foreach ($out as &$sides) {
            foreach ($sides as &$points) {
                uksort($points, static fn ($a, $b) => $order[$a] <=> $order[$b]);
            }
        }
        unset($sides, $points);

        return $out;
    }

    /**
     * A saved pre-race snapshot (race_analyses.pre_race) with each runner's measured topics added: "up" = its advantages,
     * "dn" = its risks. PatternStats counts them over many races.
     */
    public static function addTopics(array $preRace, array $measured): array
    {
        foreach ($preRace['runners'] ?? [] as $i => $r) {
            foreach (['up' => 'advantages', 'dn' => 'risks'] as $key => $side) {
                $topics = array_keys($measured[(string) ($r['n'] ?? '')][$side] ?? []);
                if ($topics !== []) {
                    $preRace['runners'][$i][$key] = $topics;
                }
            }
        }

        return ['measured' => true] + $preRace;
    }

    /**
     * The analysis with only measurable advantages and risks on its tips: the AI's points with a figure from the data,
     * then the measured ones about something else, up to MAX a side.
     *
     * @param array  $measured forField()
     * @param string $data     everything the AI was given about the race, to check its figures against
     */
    public static function apply(array $analysis, array $measured, string $data): array
    {
        $fix = static function (?array $tip) use ($measured, $data): ?array {
            if ($tip === null) {
                return null;
            }
            $facts = $measured[(string) $tip['number']] ?? ['advantages' => [], 'risks' => []];
            $kept  = [];
            foreach (['advantages', 'risks'] as $side) {
                $kept[$side] = array_values(array_filter($tip[$side] ?? [], static fn ($p) => self::isMeasurable($p, $data)));
            }
            // Where the AI says the same as a measured point, show the measured one: it adds the speed and the comparison
            foreach ($kept as $side => $points) {
                foreach ($points as $i => $point) {
                    foreach ($facts[$side] as $topic => $fact) {
                        if (preg_match(self::TOPICS[$topic], $point) && self::figures($point) !== [] && array_diff(self::figures($point), self::figures($fact)) === []) {
                            $points[$i] = $fact;
                            break;
                        }
                    }
                }
                $kept[$side] = array_values(array_unique($points));
            }
            $said = [...$kept['advantages'], ...$kept['risks']];
            foreach (['advantages', 'risks'] as $side) {
                foreach ($facts[$side] as $topic => $fact) {
                    if (count($kept[$side]) < self::MAX && ! preg_grep(self::TOPICS[$topic], $said)) {
                        $kept[$side][] = $fact;
                    }
                }
            }

            return $kept + $tip;
        };

        $analysis['picks']    = array_map($fix, $analysis['picks'] ?? []);
        $analysis['value']    = $fix($analysis['value'] ?? null);
        $analysis['roughie']  = $fix($analysis['roughie'] ?? null);
        $analysis['measured'] = true; // the form guide says so when a side has no measurable point

        return $analysis;
    }

    /**
     * Has a figure that measures something, and every figure of it is in the data. Labels do not count on their own:
     * runner numbers, references like G1, box or barrier numbers, track ratings (Heavy10) and race distances.
     */
    public static function isMeasurable(string $point, string $data): bool
    {
        $text = (string) preg_replace('/#\d+|\b[GCRM]\d+\b/', '', $point);
        $label = '/\b(?:box|barrier|gate|draw|good|soft|heavy|firm|synthetic)\s?\d+\b|\b\d{3,4}m\b/i';
        if (! preg_match(self::FIGURE, (string) preg_replace($label, '', $text)) || ! preg_match_all(self::FIGURE, $text, $m)) {
            return false;
        }
        preg_match_all(self::FIGURE, $data, $all);
        $number = static fn ($v) => (string) (float) str_replace(',', '', $v);
        $known  = array_flip(array_map($number, $all[0]));
        foreach ($m[0] as $figure) {
            $v = $number($figure);
            // Small whole numbers are counts and placings, read from the form string: they are not written in the data
            // and the last placings may be quoted from it, e.g. 14211
            if (! isset($known[$v]) && ((float) $v > 10 || str_contains($v, '.')) && ! (strlen($figure) >= 3 && ctype_digit($figure) && str_contains($data, $figure))) {
                return false;
            }
        }

        return true;
    }

    /** The figures of a point, without runner numbers, races and references. @return list<string> */
    private static function figures(string $text): array
    {
        preg_match_all(self::FIGURE, (string) preg_replace('/#\d+|\b[GCRM]\d+\b/', '', $text), $m);

        return array_map(static fn ($v) => (string) (float) str_replace(',', '', $v), $m[0]);
    }

    private static function nth(int $n): string
    {
        return $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
    }

    /**
     * The race as the analysis saw it: its odds, price moves and scratchings put back from the saved snapshot. No price in
     * the snapshot = none when it was analysed.
     *
     * @param array $preRace race_analyses.pre_race, decoded
     */
    public static function beforeRace(array $race, array $preRace): array
    {
        $seen = array_column($preRace['runners'], null, 'n');
        foreach ($race['runners'] as &$r) {
            $snapshot = $seen[(string) ($r['number'] ?? '')] ?? null;
            if ($snapshot !== null) {
                $r['scratched'] = ! empty($snapshot['scr']);
            }
            $r['odds'] = $snapshot['odd'] ?? null;
            $r         = self::movesUntil($r, $r['odds']);
        }
        unset($r);

        return $race;
    }

    /** The runner with its "Price moves" line ending at the price the analysis saw; without that price the line goes. */
    private static function movesUntil(array $runner, mixed $odds): array
    {
        if (! isset($runner['details'])) {
            return $runner;
        }

        $details = [];
        foreach ($runner['details'] as $d) {
            if (str_starts_with((string) $d, 'Price moves:')) {
                $d = preg_match('/opened \$([\d.]+)/', (string) $d, $m) ? RacingFeeds::moveLine((float) $m[1], (float) $odds) : '';
            }
            if ($d !== '') {
                $details[] = $d;
            }
        }

        return ['details' => $details] + $runner;
    }

    /**
     * Recent form from an Australian form string, most recent start on the right: last finishing position
     * (0 = 10th or worse), wins and top-3 finishes in the last 5 starts, and the number of starts shown.
     * Letters (x = spell, f = fell, etc.) are skipped.
     *
     * @return array{last: ?int, wins5: int, places5: int, starts: int}
     */
    private static function form(string $form): array
    {
        $clean  = (string) preg_replace('/\D/', '', $form);
        $digits = $clean === '' ? [] : array_map('intval', str_split($clean));
        $last5  = array_slice($digits, -5);
        $last   = $digits !== [] ? end($digits) : null;

        return [
            'last'    => $last === null ? null : ($last === 0 ? 10 : $last),
            'wins5'   => count(array_filter($last5, static fn ($d) => $d === 1)),
            'places5' => count(array_filter($last5, static fn ($d) => $d >= 1 && $d <= 3)),
            'starts'  => count($digits),
        ];
    }

    /**
     * Rank 1..n of each value (lowest first when $lowFirst); equal values share a rank, nulls get none.
     *
     * @param array<string, float|null> $values
     *
     * @return array<string, int>
     */
    private static function ranks(array $values, bool $lowFirst): array
    {
        $known = array_filter($values, static fn ($v) => $v !== null);
        $ranks = [];
        foreach ($known as $k => $v) {
            $ranks[$k] = 1 + count(array_filter($known, static fn ($o) => $lowFirst ? $o < $v - 1e-9 : $o > $v + 1e-9));
        }

        return $ranks;
    }
}
