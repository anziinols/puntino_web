<?php

namespace App\Libraries;

/**
 * Patterns for the analysis page: in which kinds of race the tickets hit most and least, which facts decide that, at which
 * tracks, and how the races finish by our choices (1st choice = the likeliest runner, and so on).
 *
 * A few hundred saved races are too few to tell a pattern from luck, so the 10,483 past races of the page's past test stand
 * beside them (PAST). Kinds of race and tracks are ranked by what to expect of them next (expect()), on both together.
 * Pure but for that file: no database. How this was tested: dev_guide/quinella-trifecta-review.md, section 14.
 */
final class TicketPatterns
{
    /**
     * The past races: 11 to 28 December 2026, five or more runners, final odds. One line each: what the race was, the prices
     * of the 1st and the 4th choice, where the choices finished ("1302" = the 1st won, the 2nd was third, the 3rd unplaced,
     * the 4th second), the chance of each size of ticket and of the first 3 in hundredths of a percent, and which of them hit.
     */
    private const PAST = APPPATH . 'Data/past-races.csv';

    /** Days with past races (the 28th has four of them), to say how often a kind of race comes. */
    private const PAST_DAYS = 17;

    /**
     * What is known of a race before it starts. bands = the groups of a number, each up to its limit (not included); names =
     * the groups of a name, where one that is not listed goes by its own name. say = how a kind of race puts it.
     */
    private const FACTS = [
        'type'      => ['name' => 'Race type', 'say' => '%s', 'names' => TicketStats::DISCIPLINES],
        'country'   => ['name' => 'Country', 'say' => '%s', 'names' => [
            'AUS' => 'Australia', 'NZ' => 'New Zealand', 'UK' => 'UK', 'IRE' => 'Ireland', 'USA' => 'USA', 'CA' => 'Canada', 'FR' => 'France', 'JPN' => 'Japan',
            'SWE' => 'Sweden', 'NOR' => 'Norway', 'DNK' => 'Denmark', 'FIN' => 'Finland', 'DEU' => 'Germany', 'ITA' => 'Italy', 'ESP' => 'Spain', 'TUR' => 'Turkey',
            'SAF' => 'South Africa', 'HK' => 'Hong Kong', 'SGP' => 'Singapore', 'MYS' => 'Malaysia', 'KOR' => 'South Korea', 'IND' => 'India', 'BHR' => 'Bahrain',
            'ARG' => 'Argentina', 'BRA' => 'Brazil', 'CHI' => 'Chile', 'URY' => 'Uruguay', 'PAN' => 'Panama', 'MEX' => 'Mexico', 'JAM' => 'Jamaica',
        ]],
        'runners'   => ['name' => 'Number of runners', 'say' => '%s runners', 'bands' => [[7, '5 or 6'], [9, '7 or 8'], [12, '9 to 11'], [INF, '12 or more']]],
        'favourite' => ['name' => 'Price of the favourite', 'say' => 'favourite %s', 'bands' => [[1.6, 'under $1.60'], [2, '$1.60 to $1.99'], [3, '$2 to $2.99'], [4, '$3 to $3.99'], [INF, '$4 or more']]],
        'fourth'    => ['name' => 'Price of the 4th choice', 'say' => '4th choice %s', 'bands' => [[6, 'under $6'], [8, '$6 to $7.99'], [11, '$8 to $10.99'], [16, '$11 to $15.99'], [INF, '$16 or more']]],
        'bankers'   => ['name' => 'Bankers', 'say' => '%s', 'bands' => [[1, 'no banker'], [2, 'one banker'], [INF, 'two bankers']]],
        'number'    => ['name' => 'Race number', 'say' => 'race %s', 'bands' => [[4, '1 to 3'], [7, '4 to 6'], [10, '7 to 9'], [INF, '10 or later']]],
        'hour'      => ['name' => 'Time of day', 'say' => '%s', 'bands' => [[4, '00:00 to 04:00 UTC'], [8, '04:00 to 08:00 UTC'], [12, '08:00 to 12:00 UTC'], [16, '12:00 to 16:00 UTC'], [20, '16:00 to 20:00 UTC'], [INF, '20:00 to 24:00 UTC']]],
    ];

    /** A kind of race is two of these facts together. */
    private const COMBINED = ['type', 'country', 'runners', 'favourite', 'fourth', 'bankers'];

    /**
     * What the odds said counts as much as the hits of this many races when kinds of race and tracks are ranked. Found by
     * trying: with it, half of the past races told best how the other half would go.
     */
    private const WEIGHT = 400;

    /** Races a kind of race and a track need to be listed, how many of each are, and in how many of them one fact may be. */
    private const MIN_KIND  = 100;
    private const MIN_TRACK = 40;
    private const LISTED    = 5;
    private const REPEATED  = 2;

    /** Of a fact that has names (countries) the most common ones are shown. */
    private const NAMES = 9;

    /** Later choices than this one are counted together. */
    private const CHOICES = 6;

    /**
     * @param list<array{0: array, 1: array}> $counted the saved races that count, each with what its tickets did:
     *                                                 TicketStats::build()['counted']
     * @param array                           $f       the choices of the page, as for TicketStats::build(), and its discipline
     * @param ?string                         $file    the past races; null = PAST
     *
     * @return array{
     *     races: array{past: int, saved: int},
     *     tickets: array<string, array{
     *         all: array{past: array, saved: array},
     *         facts: list<array{fact: string, name: string, decides: float, groups: list<array{group: int|string, label: string, past: array, saved: array}>}>,
     *         most: array, least: array, tracksMost: array, tracksLeast: array
     *     }>,
     *     finish: array{past: array, saved: array}
     * } tickets = by each ticket shown (TicketStats::shown()); every past and saved is a total as TicketStats gives them.
     *     facts = the one that decides most first; decides = how far its groups are apart, in points of the hit rate, without
     *     what luck alone would give. most, least, tracksMost and tracksLeast = found()
     */
    public static function build(array $counted, array $f, ?string $file = null): array
    {
        $shown     = TicketStats::shown($f);
        $countries = [];
        $past      = self::table(self::past($file ?? self::PAST, $f, $shown, $countries));
        $saved     = self::table(self::saved($counted, $f, $shown, $countries));
        $tickets   = [];

        foreach ($shown as $ticket) {
            $total = static fn (string $set, int|string $key): array => [
                'past'  => self::total($past, $ticket, $past[$set][$key] ?? []),
                'saved' => self::total($saved, $ticket, $saved[$set][$key] ?? []),
            ];
            $each  = static function (string $set) use ($past, $saved, $total): array {
                $keys = array_keys($past[$set] + $saved[$set]);

                return array_combine($keys, array_map(static fn ($key) => $total($set, $key), $keys));
            };
            $all    = $total('all', 'all');
            $facts  = $each('facts');
            $kinds  = array_filter($each('kinds'), static fn ($t, $key) => self::races($t) >= self::MIN_KIND && self::isKind($key, $t, $facts), ARRAY_FILTER_USE_BOTH);
            $tracks = array_filter($each('tracks'), static fn ($t) => self::races($t) >= self::MIN_TRACK);
            $found  = static fn (string $set, array $totals, int $side): array => self::found($set, $totals, $side, $all, $past, $saved, $ticket);

            $tickets[$ticket] = [
                'all'         => $all,
                'facts'       => self::facts($all, $facts, array_map(static fn ($i) => $total('chances', "{$ticket}={$i}"), range(0, 9))),
                'most'        => $found('kinds', $kinds, 1),
                'least'       => $found('kinds', $kinds, -1),
                'tracksMost'  => $found('tracks', $tracks, 1),
                'tracksLeast' => $found('tracks', $tracks, -1),
            ];
        }

        return [
            'races'   => ['past' => count($past['finish']), 'saved' => count($saved['finish'])],
            'tickets' => $tickets,
            'finish'  => ['past' => self::finish($past['finish']), 'saved' => self::finish($saved['finish'])],
        ];
    }

    /**
     * How often a ticket should hit in the next races of a group: its hits so far, held back by what the odds said the more
     * the fewer races there are. A track with 33 hits in 41 races where the odds said 26 has mostly been lucky.
     *
     * @param array{past: array, saved: array} $t
     */
    public static function expect(array $t): float
    {
        $races = self::races($t);
        $said  = ($t['past']['expected'] + $t['saved']['expected']) / max(1, $races);

        return ($t['past']['hits'] + $t['saved']['hits'] + self::WEIGHT * $said) / ($races + self::WEIGHT);
    }

    /** How many races of a kind come in a day, in the past races. */
    public static function aDay(array $past): float
    {
        return $past['races'] / self::PAST_DAYS;
    }

    // ---------------- The races, saved and past, in the same form ----------------

    /**
     * The past races that count with the choices of the page.
     *
     * @param array<string, string> $countries gets the country of each track (trackKey()), for tickets saved without one
     */
    private static function past(string $file, array $f, array $shown, array &$countries): iterable
    {
        $lines   = file($file, FILE_IGNORE_NEW_LINES);
        $columns = array_flip(explode(',', $lines[0]));
        $all     = $f['races'] === 'all';
        unset($lines[0]);

        // The columns of each ticket shown, from its smallest size to its biggest, and the place of each in the last column
        $sizes = [];
        foreach ($shown as $ticket) {
            $sizes[$ticket] = $ticket === 'top3' ? ['top3'] : array_map(static fn ($size) => $ticket[0] . $size, TicketStats::TICKETS[$ticket]['sizes']);
        }
        $place = array_flip(array_slice(array_keys($columns), $columns['q1'], -1));

        foreach ($lines as $line) {
            $race = explode(',', $line);
            $type = $race[$columns['type']];
            $countries[self::trackKey($race[$columns['track']], $type)] = $race[$columns['country']];
            if (($f['discipline'] ?? '') !== '' && ! str_contains($f['discipline'], $type)) {
                continue;
            }

            $did = [];
            foreach ($sizes as $ticket => $names) {
                foreach ($names as $name) { // as TicketStats::ticket(): the smallest that reaches the bar, or else the biggest
                    if ($race[$columns[$name]] >= 100 * $f['bar']) {
                        break;
                    }
                }
                // As TicketStats::strong(): the best pair goes by its three pairs, the first 3 by a banker
                if ($all || ($ticket === 'top3' ? $race[$columns['bankers']] > 0 : $race[$columns[$ticket === 'q1' ? 'q3' : $name]] >= 100 * $f['bar'])) {
                    $did[$ticket] = [$race[$columns[$name]] / 10000, $race[$columns['hits']][$place[$name]] === '1'];
                }
            }
            if ($did !== []) {
                yield ['type' => $type, 'country' => $race[$columns['country']], 'track' => $race[$columns['track']], 'number' => (int) $race[$columns['number']],
                    'hour' => (int) $race[$columns['hour']], 'runners' => (int) $race[$columns['runners']], 'favourite' => (float) $race[$columns['favourite']],
                    'fourth' => (float) $race[$columns['fourth']], 'bankers' => (int) $race[$columns['bankers']], 'finish' => $race[$columns['finish']], 'did' => $did];
            }
        }
    }

    /** The saved races that count with the choices of the page. */
    private static function saved(array $counted, array $f, array $shown, array $countries): iterable
    {
        foreach ($counted as [$row, $score]) {
            $did = [];
            foreach ($shown as $ticket) {
                if ($f['races'] === 'all' || $score[$ticket]['strong']) {
                    $did[$ticket] = [$score[$ticket]['chance'], $score[$ticket]['hit']];
                }
            }
            if ($did === []) {
                continue;
            }
            $tickets = json_decode($row['tickets'], true);
            $prices  = array_values(json_decode($row['odds'], true));
            sort($prices);

            yield ['type' => $row['discipline'], 'country' => ($tickets['country'] ?? '') ?: ($countries[self::trackKey($row['meeting'], $row['discipline'])] ?? ''), 'track' => $row['meeting'],
                'number' => preg_match('/^R(\d+)/', $row['race_title'], $m) ? (int) $m[1] : null, 'hour' => (int) date('G', strtotime($row['race_start'])), 'runners' => (int) $row['field'],
                'favourite' => $prices[0] ?? null, 'fourth' => $prices[3] ?? null, 'bankers' => count($tickets['bankers']), 'finish' => $score['top3']['finish'], 'did' => $did];
        }
    }

    /**
     * Races put together for counting. Columns instead of one array for each race: thousands fit in a few megabytes.
     *
     * @return array{chance: array, hit: array, finish: list<string>, all: array, facts: array, chances: array, kinds: array, tracks: array}
     *     chance and hit = by ticket and race; the last five = the races in each group, all of them under 'all'
     */
    private static function table(iterable $races): array
    {
        $table = ['chance' => [], 'hit' => [], 'finish' => [], 'all' => ['all' => []], 'facts' => [], 'chances' => [], 'kinds' => [], 'tracks' => []];
        $known = []; // fact => value => its group: most values come many times
        $pairs = [];
        foreach (self::COMBINED as $j => $one) {
            foreach (array_slice(self::COMBINED, $j + 1) as $two) {
                $pairs[] = [$one, $two];
            }
        }
        $i = 0;

        foreach ($races as $race) {
            $table['finish'][$i] = $race['finish'];
            $table['all']['all'][] = $i;
            $table['tracks'][self::trackKey($race['track'], $race['type'])][] = $i;

            foreach ($race['did'] as $ticket => [$chance, $hit]) {
                $table['chance'][$ticket][$i] = $chance;
                $table['hit'][$ticket][$i]    = $hit;
                $table['chances'][$ticket . '=' . min(9, (int) floor(10 * $chance + 1e-9))][] = $i;
            }

            $groups = [];
            foreach (self::FACTS as $fact => $_) {
                $group = $known[$fact][(string) $race[$fact]] ??= self::group($fact, $race[$fact]);
                if ($group !== '') {
                    $groups[$fact] = $group;
                    $table['facts'][$group][] = $i;
                }
            }
            foreach ($pairs as [$one, $two]) {
                if (isset($groups[$one], $groups[$two])) {
                    $table['kinds'][$groups[$one] . '&' . $groups[$two]][] = $i;
                }
            }
            $i++;
        }

        return $table;
    }

    /** The group a race is in by a fact: "runners=0" = the first band in its list, "country=UK" = that name. '' = not known. */
    private static function group(string $fact, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        foreach (self::FACTS[$fact]['bands'] ?? [] as $i => [$limit]) {
            if ($value < $limit) {
                return "{$fact}={$i}";
            }
        }

        return "{$fact}={$value}";
    }

    /** One track can have races of more than one type, on courses of their own. */
    private static function trackKey(string $track, string $type): string
    {
        return trim($track) . '|' . $type;
    }

    /** What a ticket did in these races, as TicketStats counts it. Races where it does not count are left out. */
    private static function total(array $table, string $ticket, array $races): array
    {
        $chances = $table['chance'][$ticket] ?? [];
        $hit     = $table['hit'][$ticket] ?? [];
        $total   = ['races' => 0, 'hits' => 0, 'expected' => 0.0, 'variance' => 0.0];

        foreach ($races as $i) {
            if (isset($chances[$i])) {
                $chance = $chances[$i];
                $total['races']++;
                $total['hits']     += $hit[$i] ? 1 : 0;
                $total['expected'] += $chance;
                $total['variance'] += $chance * (1 - $chance);
            }
        }

        return $total;
    }

    /** @param array{past: array, saved: array} $t */
    private static function races(array $t): int
    {
        return $t['past']['races'] + $t['saved']['races'];
    }

    // ---------------- What stands out ----------------

    /**
     * Which facts decide whether a ticket hits, the strongest first, each with its groups: bands in their order, names (the
     * NAMES most common ones) by how many races they have.
     *
     * @param array<string, array> $totals  every group of FACTS ("runners=0")
     * @param list<array>          $chances the races by the ticket's own chance, in steps of 10%: the first fact of all
     */
    private static function facts(array $all, array $totals, array $chances): array
    {
        $facts = ['chance' => $chances] + array_fill_keys(array_keys(self::FACTS), []);
        foreach ($totals as $key => $t) {
            [$fact, $group] = explode('=', $key, 2);
            $facts[$fact][$group] = $t;
        }

        // A group with less than one race in a hundred says little
        $least = max(TicketStats::MIN_RACES, self::races($all) / 100);
        $list  = [];
        foreach ($facts as $fact => $groups) {
            $groups = array_filter($groups, static fn ($t) => self::races($t) >= $least);
            if (count($groups) < 2) {
                continue;
            }
            if (isset(self::FACTS[$fact]['names'])) {
                uasort($groups, static fn ($a, $b) => self::races($b) <=> self::races($a));
                $groups = array_slice($groups, 0, self::NAMES, true);
            } else {
                ksort($groups);
            }
            $list[] = ['fact' => $fact, 'name' => self::FACTS[$fact]['name'] ?? 'Chance on the ticket', 'decides' => self::decides($groups), 'groups' => array_map(
                static fn ($group, $t) => ['group' => $group, 'label' => $fact === 'chance' ? (10 * $group) . ' to ' . (10 * $group + 10) . '%' : self::label($fact, $group)] + $t, array_keys($groups), $groups)];
        }
        usort($list, static fn ($a, $b) => $b['decides'] <=> $a['decides']);

        return $list;
    }

    private static function label(string $fact, int|string $group): string
    {
        return self::FACTS[$fact]['bands'][$group][1] ?? self::FACTS[$fact]['names'][$group] ?? (string) $group;
    }

    /** How far the hit rates of the groups are from the average of all, in points; what luck alone would give is taken off. */
    private static function decides(array $groups): float
    {
        $races  = array_sum(array_map(self::races(...), $groups));
        $hits   = static fn ($t) => $t['past']['hits'] + $t['saved']['hits'];
        $rate   = array_sum(array_map($hits, $groups)) / $races;
        $spread = array_sum(array_map(static fn ($t) => self::races($t) * ($hits($t) / self::races($t) - $rate) ** 2, $groups)) / $races;

        return 100 * sqrt(max(0, $spread - count($groups) * $rate * (1 - $rate) / $races));
    }

    /** Are these two facts more than one of them alone? "Favourite $4 or more" and "no banker" are the same races. */
    private static function isKind(string $key, array $t, array $facts): bool
    {
        foreach (explode('&', $key) as $one) {
            if (self::races($t) > .9 * self::races($facts[$one])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The groups where a ticket hits most (side 1) or least (side -1), by what to expect of them. Not listed: a group of which
     * no more is to be expected than of all races, give or take what luck explains; and one that says little new, as half of
     * its races are in groups listed before it or one of its facts has been in REPEATED of them.
     *
     * It goes by expect() throughout, never by the hits alone: tracks chosen by their hits did no better than others in the
     * races that followed.
     *
     * @param string $set    'kinds' or 'tracks'
     * @param array  $totals group => its races, past and saved
     *
     * @return array{list: list<array{label: list<string>, past: array, saved: array}>, any: array{past: array, saved: array}}
     *     label = in words, a part for each fact; any = the races in one or more of the groups, each counted once
     */
    private static function found(string $set, array $totals, int $side, array $all, array $past, array $saved, string $ticket): array
    {
        $average = ($all['past']['hits'] + $all['saved']['hits']) / max(1, self::races($all));
        $expect  = array_map(self::expect(...), $totals);
        $side > 0 ? arsort($expect) : asort($expect);
        $list = $in = $inSaved = $used = [];

        foreach ($expect as $key => $rate) {
            if (count($list) === self::LISTED) {
                break;
            }
            if ($side * ($rate - $average) < 3 * sqrt($average * (1 - $average) / (self::races($totals[$key]) + self::WEIGHT))) {
                continue;
            }
            $these = array_fill_keys(array_filter($past[$set][$key] ?? [], static fn ($i) => isset($past['chance'][$ticket][$i])), true);
            $parts = explode('&', $key);
            if (count(array_intersect_key($these, $in)) > count($these) / 2 || max(array_map(static fn ($one) => $used[$one] ?? 0, $parts)) >= self::REPEATED) {
                continue;
            }
            foreach ($parts as $one) {
                $used[$one] = ($used[$one] ?? 0) + 1;
            }
            $in      += $these;
            $inSaved += array_fill_keys($saved[$set][$key] ?? [], true);
            $list[]   = ['label' => $set === 'tracks' ? self::trackLabel($key) : self::kindLabel($key)] + $totals[$key];
        }

        return ['list' => $list, 'any' => ['past' => self::total($past, $ticket, array_keys($in)), 'saved' => self::total($saved, $ticket, array_keys($inSaved))]];
    }

    private static function kindLabel(string $key): array
    {
        return array_map(static function (string $one): string {
            [$fact, $group] = explode('=', $one, 2);

            return ucfirst(sprintf(self::FACTS[$fact]['say'], self::label($fact, $group)));
        }, explode('&', $key));
    }

    private static function trackLabel(string $key): array
    {
        return [substr($key, 0, -2), TicketStats::DISCIPLINES[substr($key, -1)]];
    }

    // ---------------- How the races finish ----------------

    /**
     * How races finished by our choices. Every number is a count of races; a dead heat counts for each of its runners.
     *
     * @param list<string> $finishes as in PAST
     *
     * @return array{
     *     races: int, places: array<int, array{1: int, 2: int, 3: int, in: int}>, quinellas: array<string, int>, trifectas: array<string, int>,
     *     ours: array<int, int>, failed: array<int, int>, instead: array<int, int>
     * } places = by choice (CHOICES = that one or a later one): won, second, third, and in the first three; quinellas and
     *     trifectas = the winning one by its choices in any order ("1-2", "1-2-4"), most often first; ours = how many of our first
     *     3 came in the first three; and of the races where one did not: which of them failed, and which choice came in instead
     *     (CHOICES = that one or later)
     */
    private static function finish(array $finishes): array
    {
        $count = ['races' => count($finishes), 'places' => array_fill(1, self::CHOICES, [1 => 0, 2 => 0, 3 => 0, 'in' => 0]), 'quinellas' => [], 'trifectas' => [],
            'ours' => [3 => 0, 2 => 0, 1 => 0, 0 => 0], 'failed' => [1 => 0, 2 => 0, 3 => 0], 'instead' => array_fill(4, self::CHOICES - 3, 0)];

        foreach (array_count_values($finishes) as $finish => $races) { // many races finish alike
            $at = [1 => [], 2 => [], 3 => []]; // the choices that finished in each place
            foreach (str_split((string) $finish) as $i => $place) {
                if ($place !== '0') {
                    $at[$place][] = $i + 1;
                }
            }
            $placed = array_merge(...$at);

            $seen = [];
            foreach ($at as $place => $choices) {
                foreach ($choices as $choice) {
                    $row = min($choice, self::CHOICES);
                    $seen[$row][$place] = $seen[$row]['in'] = true;
                }
            }
            foreach ($seen as $row => $in) {
                foreach ($in as $what => $_) {
                    $count['places'][$row][$what] += $races;
                }
            }

            foreach (['quinellas' => 2, 'trifectas' => 3] as $bet => $size) {
                foreach (self::winners($at, $size) as $won) {
                    $count[$bet][$won] = ($count[$bet][$won] ?? 0) + $races;
                }
            }

            $ours   = array_intersect([1, 2, 3], $placed);
            $others = array_diff($placed, [1, 2, 3]);
            $count['ours'][count($ours)] += $races;
            if (count($ours) === 2 && $others !== []) {
                $count['failed'][current(array_diff([1, 2, 3], $ours))] += $races;
                $count['instead'][min(self::CHOICES, min($others))] += $races;
            }
        }
        arsort($count['quinellas']);
        arsort($count['trifectas']);

        return $count;
    }

    /**
     * The choices that finished first and second, or in the first three, in number order. After a dead heat for the last of
     * these places there is one for each runner in it.
     *
     * @param array{1: list<int>, 2: list<int>, 3: list<int>} $at the choices by place
     *
     * @return list<string>
     */
    private static function winners(array $at, int $size): array
    {
        $before = [];
        foreach (array_slice($at, 0, $size) as $choices) {
            if (count($before) + count($choices) >= $size) {
                $last = count($before) + 1 === $size ? array_map(static fn ($choice) => [$choice], $choices) : [array_slice($choices, 0, $size - count($before))];

                return array_map(static function (array $some) use ($before): string {
                    $won = [...$before, ...$some];
                    sort($won);

                    return implode('-', $won);
                }, $last);
            }
            $before = [...$before, ...$choices];
        }

        return []; // no such place in the result
    }
}
