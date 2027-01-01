<?php

namespace App\Libraries;

/**
 * How the saved tickets and top 3s did (RaceTicketModel), for the Results tab, the form guide and the analysis page. Pure: no database.
 *
 * A ticket hits when the winning quinella or trifecta is on it, dead heats included. A top 3 (our first 3: the three likeliest
 * runners of a race, by the odds or by the odds and our own formula) hits when all three of them finish in the first three, in any order. Hits are set against the chances given when they
 * were saved, so a run of easy races does not look like an improvement. What a ticket paid back counts only where the tote
 * dividends are known. Not counted: races that were abandoned or have no result, and races that lost a runner after their
 * tickets were saved (bets on it are refunded, and the chances no longer hold).
 */
final class TicketStats
{
    public const DISCIPLINES = ['T' => 'Thoroughbred', 'G' => 'Greyhound', 'H' => 'Harness'];

    /**
     * The tickets of a race. sizes = how many quinella pairs it holds, or the most trifecta bets (ExoticChances::PAIRS and
     * TRIFECTA_BETS). One with several sizes grows with the race: it is the smallest that reaches the bar, or else the biggest.
     * past = the same ticket on past races at their final odds, in those where it was strong at each bar (ExoticChances::BARS)
     * and in all, where one that grows does so up to the default bar: hits, races, and what each $1 paid back
     * (dev_guide/quinella-trifecta-review.md, section 15).
     */
    public const TICKETS = [
        'q1'    => ['name' => 'Quinella: best pair',            'bet' => 'quinella', 'sizes' => [1],  'past' => [60 => [697, 1928, 1.02], 70 => [308, 705, 1.08], 80 => [76, 147, 1.03], 'all' => [2140, 10483, .94]]],
        'q3'    => ['name' => 'Quinella: best 3 pairs',         'bet' => 'quinella', 'sizes' => [3],  'past' => [60 => [1337, 1928, .96], 70 => [547, 705, .94], 80 => [114, 147, .72], 'all' => [4685, 10483, .95]]],
        'q6'    => ['name' => 'Quinella: best 6 pairs',         'bet' => 'quinella', 'sizes' => [6],  'past' => [60 => [4951, 6586, .96], 70 => [3462, 4308, .94], 80 => [1719, 1975, .91], 'all' => [6696, 10483, .94]]],
        'qgrow' => ['name' => 'Quinella: grows with the race',  'bet' => 'quinella', 'sizes' => ExoticChances::PAIRS, 'past' => [60 => [4624, 6586, .98], 70 => [3363, 4308, .94], 80 => [1698, 1975, .90], 'all' => [6597, 10483, .94]]],
        't6'    => ['name' => 'Trifecta: up to 6 bets',         'bet' => 'trifecta', 'sizes' => [6],  'past' => [60 => [29, 42, 1.01], 70 => [4, 6, 1.78], 80 => [1, 1, 1.47], 'all' => [1887, 10483, .88]]],
        't12'   => ['name' => 'Trifecta: up to 12 bets',        'bet' => 'trifecta', 'sizes' => [12], 'past' => [60 => [279, 415, .90], 70 => [86, 117, .76], 80 => [21, 26, .88], 'all' => [2969, 10483, .89]]],
        't24'   => ['name' => 'Trifecta: up to 24 bets',        'bet' => 'trifecta', 'sizes' => [24], 'past' => [60 => [1441, 1970, .96], 70 => [767, 954, .94], 80 => [301, 338, .98], 'all' => [4328, 10483, .87]]],
        't60'   => ['name' => 'Trifecta: up to 60 bets',        'bet' => 'trifecta', 'sizes' => [60], 'past' => [60 => [4361, 5748, .85], 70 => [3114, 3831, .84], 80 => [1602, 1814, .80], 'all' => [6300, 10483, .86]]],
        'tgrow' => ['name' => 'Trifecta: grows with the race',  'bet' => 'trifecta', 'sizes' => ExoticChances::TRIFECTA_BETS, 'past' => [60 => [4095, 5748, .88], 70 => [3035, 3831, .85], 80 => [1592, 1814, .80], 'all' => [6221, 10483, .87]]],
    ];

    /** The top 3 in the same past races, where its own chance reached each bar (ExoticChances::TOP3_BARS) and in all: hits, races. */
    public const TOP3_PAST = [20 => [781, 2627], 30 => [302, 807], 40 => [111, 231], 'all' => [1577, 10483]];

    /**
     * The fits of a top 3 (FirstThreeFit), best first. past = the same races, each judged by weights learned on other days:
     * hits, races, and the share of hits their odds promised. Tickets saved before 29 December 2026 have no fit.
     */
    public const FITS = [
        'good'   => ['name' => 'Good fit',   'past' => [480, 3145, .130]],
        'normal' => ['name' => 'Normal fit', 'past' => [739, 4193, .167]],
        'poor'   => ['name' => 'Poor fit',   'past' => [358, 3145, .132]],
    ];

    /**
     * The signs of a roughie (Roughies), best first. past = the roughies of the same races, picked by weights learned on other
     * days: how many finished in the first three, how many there were, and the share their odds promised. Tickets saved before
     * 29 December 2026 have no roughies.
     */
    public const SIGNS = [
        'good'   => ['name' => 'Good signs',   'past' => [2947, 8179, .332]],
        'normal' => ['name' => 'Normal signs', 'past' => [3299, 8823, .374]],
        'poor'   => ['name' => 'Poor signs',   'past' => [1330, 3964, .371]],
    ];

    /** The same races: in how many a roughie came in, and in how many the top 3 and the roughies held the whole first three; races. */
    public const ROUGHIES_PAST = ['in' => [6610, 10483], 'held' => [6183, 10483]];

    /**
     * Third place from outside our five, the top 3 and the roughies, in the same races: in how many it did, races; the same by
     * the chance of it (the third place of outside in ExoticChances::forRace()); and in how many of those where it did one of the two runners named took it.
     */
    public const THIRD_PAST = [
        'all'   => [2442, 10483],
        'by'    => ['under 10%' => [31, 1691], '10 to 19%' => [366, 2625], '20 to 29%' => [726, 2745], '30 to 39%' => [751, 2178], '40% or more' => [568, 1244]],
        'named' => [1570, 2442],
    ];

    /**
     * First, second and third place going outside our five in the same races, and at least one of them, by prices alone: in how many
     * they went to none of the five shortest, races.
     */
    public const OUTSIDE_PAST = ['places' => [[988, 10483], [1702, 10483], [2460, 10483]], 'any' => [4332, 10483]];

    /**
     * Our own 3 of UK greyhound races (DogScore) and the first 3 by the odds in the same races of December 2025 to December 2026,
     * with weights learned on earlier days only: races, how often all 3 finished in the first three, and how many of the 3 did;
     * changed = the races in which the two differ.
     */
    public const OWN_PAST = [
        'all'     => ['races' => 46311, 'odds' => ['hits' => 8870, 'placed' => 91509], 'own' => ['hits' => 9117, 'placed' => 91987]],
        'changed' => ['races' => 10858, 'odds' => ['hits' => 1489, 'placed' => 20267], 'own' => ['hits' => 1736, 'placed' => 20745]],
        'surer'   => .0206, // ownResult(), per race
    ];

    /** Races needed before hits are judged against the chances given: with fewer, luck decides. */
    public const MIN_RACES = 30;

    private const NOTHING = ['races' => 0, 'hits' => 0, 'expected' => 0.0, 'variance' => 0.0, 'paidRaces' => 0, 'staked' => 0, 'back' => 0.0];

    /** Nothing added up yet of what three picks did: threeDid(). */
    private const NO_THREE = ['hits' => 0, 'quinella' => 0, 'winner' => 0, 'first' => 0, 'placed' => 0];

    /** The odds against our own 3 so far: as OWN_PAST. */
    private const NO_RACES = ['races' => 0, 'odds' => ['hits' => 0, 'placed' => 0], 'own' => ['hits' => 0, 'placed' => 0]];

    /**
     * Totals of the saved races. Every total has: races, hits, expected (the hits its chances promised) and their variance,
     * and over the races with known dividends (paidRaces) the $1 bets staked and what came back. A top 3 is no bet, so it
     * has no dividends.
     *
     * @param list<array>                                                                     $rows RaceTicketModel::saved()
     * @param array{races: string, bar: int, first3: int, quinella: string, trifecta: string} $f    races 'strong' = a ticket counts only
     *                                                                                              in races where it was strong at this bar, a top
     *                                                                                              3 only where it reached its own (first3);
     *                                                                                              quinella and trifecta = the tickets broken
     *                                                                                              down: shown()
     *
     * @return array{
     *     waiting: int, left: int, tickets: array<string, array>, halves: array<string, array{0: array, 1: array}>,
     *     groups: array<string, list<array<string, string|array>>>, roughies: array{races: int, in: int, held: int, signs: array<string, array>},
     *     outside: array{places: list<array>, any: array, runners: array, for: array<string, array>, against: array<string, array>},
     *     own: array{all: array, changed: array, surer: float, spread: float}, counted: list<array{0: array, 1: array}>
     * } waiting and left = the races listed() with these choices that have no result yet, or are not counted; tickets = by
     *     ticket (TICKETS), and 'top3'; halves = the earlier and the later half of the races, by ticket shown(); groups = by
     *     period (newest first), each with its label and a total by ticket shown(), and for 'top3' by fit (best first); roughies =
     *     of the races listed() that were saved with them: how many had one in the first three (in), in how many the top 3 and
     *     the roughies held the whole first three (held), and by their signs (SIGNS) a total that counts every roughie; outside = of the
     *     same races: for first, second and third place a total of it going outside our five, with in how many of those one of the runners
     *     named for it took it (named) and in how many races a roughie did (roughie), and a total of at least one place doing so (any). Then
     *     totals that count every runner outside our first 3 that was saved with its signs, when it finished in the first three: all of them
     *     (runners), and by each sign that spoke for or against them, the one furthest on its own side first (bySign()); own = of the races listed() that were saved with our own 3: as OWN_PAST, surer
     *     and spread being the sums of that of ownResult() and of its squares; counted = every race with a result that counts, whatever the
     *     choices, and its score(), for TicketPatterns
     */
    public static function build(array $rows, array $f): array
    {
        $shown   = self::shown($f);
        $tickets = array_fill_keys([...array_keys(self::TICKETS), 'top3'], self::NOTHING);
        $scores  = array_fill_keys($shown, []);
        $groups  = ['period' => [], 'fit' => []];
        $counted = [];
        $waiting = $left = 0;
        $rough   = ['races' => 0, 'in' => 0, 'held' => 0, 'signs' => []];
        $outside = ['places' => array_fill(0, 3, self::NOTHING + ['named' => 0, 'roughie' => 0]), 'any' => self::NOTHING, 'runners' => self::NOTHING, 'for' => [], 'against' => []];
        $own     = self::noOwn();
        $dates   = array_column($rows, 'race_date');
        $days    = $dates === [] ? 0 : (strtotime(max($dates)) - strtotime(min($dates))) / DAY;

        foreach ($rows as $row) {
            $score = self::score($row, $f['bar'], $f['first3']);
            if ($score === null) {
                if (self::listed($row, $f)) {
                    $row['status'] === null ? $waiting++ : $left++;
                }
                continue;
            }
            $counted[] = [$row, $score];
            foreach ($score as $key => $s) {
                if ($f['races'] !== 'all' && ! $s['strong']) {
                    continue;
                }
                self::add($tickets[$key], $s);
                if (! in_array($key, $shown, true)) {
                    continue;
                }
                $scores[$key][] = $s;
                foreach (self::groupsOf($row, $s, $days) as $by => [$order, $label]) {
                    $groups[$by][$order]['label'] = $label;
                    $groups[$by][$order][$key] ??= self::NOTHING;
                    self::add($groups[$by][$order][$key], $s);
                }
            }
            $saved = json_decode($row['tickets'], true);
            if (! empty($saved['roughies']) && self::listed($row, $f)) { // none = saved without them
                self::addRoughies($rough, $saved, self::result($row)['places'], $score['top3']['placed']);
                self::addOutside($outside, $saved, self::result($row)['places'], $score['top3']['outside']);
            }
            if (isset($saved['own']) && self::listed($row, $f)) { // UK greyhounds
                self::addOwn($own, self::ownResult(self::fromOdds($row), $saved['own'], self::result($row)['places']));
            }
        }

        array_walk($groups, static fn (&$rows) => ksort($rows));
        krsort($groups['period']);

        return [
            'waiting'  => $waiting,
            'left'     => $left,
            'tickets'  => $tickets,
            'halves'   => array_map(self::halves(...), $scores),
            'groups'   => array_map(array_values(...), $groups),
            'roughies' => ['signs' => array_intersect_key(array_replace(self::SIGNS, $rough['signs']), $rough['signs'])] + $rough,
            'outside'  => ['for' => self::bySign($outside['for'], 1), 'against' => self::bySign($outside['against'], -1)] + $outside,
            'own'      => $own,
            'counted'  => $counted,
        ];
    }

    /**
     * The tickets that these choices (as for build()) break down: the chosen quinella and trifecta, or 'all' sizes of either, and the top 3.
     *
     * @return list<string>
     */
    public static function shown(array $f): array
    {
        $chosen = static fn ($t, $key) => $f[$t['bet']] === $key || ($f[$t['bet']] === 'all' && count($t['sizes']) === 1); // one that grows is one of the sizes

        return [...array_keys(array_filter(self::TICKETS, $chosen, ARRAY_FILTER_USE_BOTH)), 'top3'];
    }

    /**
     * The headings of the bets on a race's card, each with its ticket: 'Quinella' and 'Trifecta', or every size of them by its name.
     *
     * @param array $f as for build()
     *
     * @return array<string, string>
     */
    public static function headings(array $f): array
    {
        $bets = [];
        foreach (array_diff(self::shown($f), ['top3']) as $key) {
            ['bet' => $bet, 'name' => $name] = self::TICKETS[$key];
            $bets[$f[$bet] === 'all' ? $name : ucfirst($bet)] = $key;
        }

        return $bets;
    }

    /** Is a saved race under the Results tab, and counted on the analysis page, with these choices (as for build()): any race, or one with a strong chosen ticket or top 3? */
    public static function listed(array $row, array $f): bool
    {
        if ($f['races'] === 'all') {
            return true;
        }
        $saved = json_decode($row['tickets'], true);
        foreach (array_diff(self::shown($f), ['top3']) as $key) {
            if (self::strong($saved, $key, $f['bar'])) {
                return true;
            }
        }

        return self::reaches(self::race($row, false)['top3'], $f['first3']);
    }

    /**
     * Is a ticket strong: does its own chance reach the bar (ExoticChances::BARS)? The best pair goes by its three pairs together.
     *
     * @param array $saved the row's tickets, decoded
     */
    public static function strong(array $saved, string $key, int $bar): bool
    {
        return self::reaches(self::ticket($saved, $key === 'q1' ? 'q3' : $key, $bar)['chance'], $bar);
    }

    /** Does a chance reach a bar in percent? It is rounded down first, as the pages show it (public/js/tickets.js does the same). */
    public static function reaches(float $chance, int $bar): bool
    {
        return floor(100 * $chance + 1e-9) >= $bar;
    }

    /**
     * A saved race with every ticket of TICKETS, and with what goes outside our five where it has roughies. Those saved up to
     * 29 December 2026 have three pairs and no trifecta of up to 60 bets, those up to 2 January 2027 not what goes outside (only the
     * chance of it for third place): they are worked out from the same saved odds. What was saved stays as it is.
     */
    public static function complete(array $row): array
    {
        $has = static fn (string $key): bool => str_contains($row['tickets'], "\"{$key}\":");
        $every   = $has((string) max(ExoticChances::TRIFECTA_BETS));
        $outside = $has('outside') || ! $has('roughies');
        if ($every && $outside) {
            return $row;
        }
        $saved = json_decode($row['tickets'], true);
        $race  = self::fromOdds($row);

        if (! $every) {
            $all               = ExoticChances::tickets($race);
            $saved['quinella'] = [...$saved['quinella'], ...array_slice($all['quinella']['pairs'], count($saved['quinella']))];
            $saved['trifecta'] += $all['trifecta']['tickets'];
        }
        if (! $outside) {
            $saved['outside'] = ExoticChances::outside($race, $saved['roughies']);
        }

        return ['tickets' => json_encode($saved)] + $row;
    }

    /**
     * What each ticket of a saved race did, by ticket (TICKETS), and whether it was strong at this bar; and under 'top3' its
     * top 3, which has a bar of its own ($first3, ExoticChances::TOP3_BARS). Null = no result yet, or not counted.
     *
     * @return array<string, array{strong: bool, chance: float, bets: int, hit: bool, back: ?float, placed?: int, finish?: string, fit?: ?string, outside?: ?list<list<int|string>>}>|null
     *     back = what $1 on each of its bets returned; null = the dividends are not known. Of a top 3 only: placed = how many
     *     of them finished in the first three; finish = where every runner finished, likeliest first: "1302" = the 1st choice
     *     won, the 2nd was third, the 3rd not in the first three; fit = a key of FITS, null = saved without one; outside = who
     *     took first, second and third place from outside our five, the top 3 and the roughies (nobody, one, or more after a dead
     *     heat), null = saved without roughies
     */
    public static function score(array $row, int $bar, int $first3): ?array
    {
        $result = self::result($row);
        if ($result === null) {
            return null;
        }
        $saved = json_decode($row['tickets'], true);
        $won   = self::winners($result['places']);
        $paid  = json_decode((string) $row['dividends'], true);
        $score = [];

        foreach (self::TICKETS as $key => ['bet' => $bet]) {
            $ticket = self::ticket($saved, $key, $bar);
            $hits   = array_filter($won[$bet], static fn ($order) => self::holds($ticket['runners'], $bet, $order));
            $back   = array_map(static fn ($order) => $paid[$bet][self::combination($bet, $order)] ?? null, $hits);

            $score[$key] = [
                'strong' => self::strong($saved, $key, $bar),
                'chance' => $ticket['chance'],
                'bets'   => $ticket['bets'],
                'hit'    => $hits !== [],
                'back'   => isset($paid[$bet]) && ! in_array(null, $back, true) ? (float) array_sum($back) : null,
            ];
        }
        $race   = self::race($row, false);
        $finish = implode('', array_map(static fn ($x) => ($place = $result['places'][$x['number']] ?? 99) <= 3 ? $place : 0, $race['runners']));
        $placed = strlen(str_replace('0', '', substr($finish, 0, 3)));
        $five   = array_column([...array_slice($race['runners'], 0, 3), ...($saved['roughies'] ?? [])], 'number');

        return $score + ['top3' => [
            'strong'  => self::reaches($race['top3'], $first3),
            'chance'  => $race['top3'],
            'bets'    => 0,
            'hit'     => $placed === 3,
            'back'    => null,
            'placed'  => $placed,
            'finish'  => rtrim($finish, '0'),
            'fit'     => $saved['fit']['mark'] ?? null,
            'outside' => isset($saved['roughies']) ? array_map(static fn ($i) => array_values(array_unique(array_diff(array_column($won['trifecta'], $i), $five))), [0, 1, 2]) : null,
        ]];
    }

    /** A saved race's runners and chances, worked out again from its saved odds (ExoticChances::chances()). */
    public static function race(array $row, bool $first3 = true): array
    {
        return ExoticChances::chances(self::fromOdds($row), $first3);
    }

    /** A saved race as ExoticChances takes one: from its saved odds, and the push of its runners where its picks went by our own formula too. */
    private static function fromOdds(array $row): array
    {
        $odds = json_decode($row['odds'], true);
        $own  = str_contains($row['tickets'], '"own":') ? json_decode($row['tickets'], true)['own'] : [];

        return (empty($own['picks']) ? [] : ['push' => $own['push']]) + ['discipline' => $row['discipline'], 'runners' => array_map(static fn ($n, $o) => ['number' => $n, 'odds' => $o], array_keys($odds), $odds)];
    }

    /**
     * One of a race's saved tickets: the smallest of its sizes that reaches the bar, or else the biggest. runners = the
     * quinella's pairs, or the trifecta's runners for first, second and third.
     *
     * @param array $saved the row's tickets, decoded
     *
     * @return array{chance: float, bets: int, runners: list<list<int|string>>}
     */
    public static function ticket(array $saved, string $key, int $bar): array
    {
        ['bet' => $bet, 'sizes' => $sizes] = self::TICKETS[$key];

        foreach ($sizes as $size) {
            if ($bet === 'trifecta') {
                $ticket = ['chance' => $saved[$bet][$size]['chance'], 'bets' => $saved[$bet][$size]['bets'], 'runners' => $saved[$bet][$size]['places']];
            } else {
                $pairs  = array_slice($saved[$bet], 0, $size);
                $ticket = ['chance' => array_sum(array_column($pairs, 'chance')), 'bets' => count($pairs), 'runners' => array_column($pairs, 'runners')];
            }
            if (self::reaches($ticket['chance'], $bar)) {
                break;
            }
        }

        return $ticket;
    }

    /**
     * One of a race's saved tickets as the lines its card shows, each set against the result: a quinella has a line for each
     * pair, a trifecta one for each place, or a single one (Box) when every place has the same runners. After a dead heat a
     * trifecta is set against the winning order it comes closest to, so all its lines hit only when the ticket did.
     *
     * @return list<array{label: string, runners: list<int|string>, chance: ?float, placed: list<int|string>, hit: ?bool}>
     *     placed = the runners that finished where the line needed them; hit = the line has all it needed, null = no result
     *     yet, or not counted
     */
    public static function lines(array $row, string $key, int $bar): array
    {
        $saved   = json_decode($row['tickets'], true);
        $result  = self::result($row);
        $won     = $result === null ? null : self::winners($result['places']);
        $runners = self::ticket($saved, $key, $bar)['runners'];
        $line    = static fn (string $label, array $runners, array $needed, callable $hit, ?float $chance = null): array => [
            'label' => $label, 'runners' => $runners, 'chance' => $chance,
            'placed' => $placed = array_values(array_intersect($runners, $needed)),
            'hit'    => $won === null ? null : $hit($placed),
        ];

        if (self::TICKETS[$key]['bet'] === 'quinella') {
            $winning = $won['quinella'] ?? [];

            return array_map(static fn ($pair, $p) => $line('', $pair, array_merge(...$winning),
                static fn () => array_filter($winning, static fn ($order) => self::holds([$pair], 'quinella', $order)) !== [], $p['chance']),
                $runners, array_slice($saved['quinella'], 0, count($runners)));
        }

        $closest = [];
        $most    = -1;
        foreach ($won['trifecta'] ?? [] as $order) {
            $filled = count(array_filter([0, 1, 2], static fn ($i) => in_array($order[$i], $runners[$i])));
            if ($filled > $most) {
                [$closest, $most] = [$order, $filled];
            }
        }
        if (count($runners[0]) === count($runners[2])) {
            return [$line('Box', $runners[0], $closest, static fn ($placed) => count($placed) === 3)];
        }

        return array_map(static fn ($i, $label) => $line($label, $runners[$i], array_slice($closest, $i, 1), static fn ($placed) => $placed !== []), [0, 1, 2], ['1st', '2nd', '3rd']);
    }

    /**
     * The runners of a saved race, likeliest first, with their chances and where they finished. The chances are worked out
     * again from the saved odds, but a banker keeps the chance it was saved with.
     *
     * @return list<array{number: int|string, odds: float, chance: float, first3: float, said?: float, banker: bool, place: ?int, hit: ?bool}>
     *     hit = it finished in the first three; place and hit are null without a result, or when the race is not counted
     */
    public static function runners(array $row): array
    {
        $bankers = array_column(json_decode($row['tickets'], true)['bankers'], 'chance', 'number');
        $result  = self::result($row);

        return array_map(static fn ($x) => [
            'number' => $x['number'],
            'odds'   => $x['odds'],
            'chance' => $x['chance'],
            'first3' => $bankers[$x['number']] ?? $x['first3'],
            'banker' => isset($bankers[$x['number']]),
            'place'  => $place = $result['places'][$x['number']] ?? null,
            'hit'    => $result === null ? null : ($place ?? 99) <= 3,
        ] + array_intersect_key($x, ['said' => 0]), self::race($row)['runners']);
    }

    /** A bet's runners as one key: a quinella in number order ("2-4"), since it wins either way round, a trifecta as it finished ("4-2-6"). */
    public static function combination(string $bet, array $runners): string
    {
        if ($bet === 'quinella') {
            sort($runners, SORT_NATURAL);
        }

        return implode('-', $runners);
    }

    /** Do the hits fit the chances given? few = too few races to tell, same = luck can explain the difference, else better or worse. */
    public static function verdict(array $t): string
    {
        return self::judge($t['races'], $t['hits'] - $t['expected'], $t['variance']);
    }

    /** Did the later races do better than the earlier ones, each against the chances given? Answers as verdict(). */
    public static function change(array $earlier, array $later): string
    {
        if (min($earlier['races'], $later['races']) === 0) {
            return 'few';
        }
        $gap      = static fn (array $t) => ($t['hits'] - $t['expected']) / $t['races'];
        $variance = static fn (array $t) => $t['variance'] / $t['races'] ** 2;

        return self::judge(min($earlier['races'], $later['races']), $gap($later) - $gap($earlier), $variance($earlier) + $variance($later));
    }

    /**
     * Luck = within three standard deviations. With two, someone who looks at the five tickets every day would be told
     * better or worse by luck alone at least once in half of all fortnights; with three, in one of 25.
     */
    private static function judge(int $races, float $difference, float $variance): string
    {
        return match (true) {
            $races < self::MIN_RACES         => 'few',
            $difference ** 2 < 9 * $variance => 'same',
            default                          => $difference > 0 ? 'better' : 'worse',
        };
    }

    /** The result a race is counted with; null = none yet, or not counted. */
    private static function result(array $row): ?array
    {
        $result = $row['status'] === 'resulted' ? json_decode($row['result'], true) : null;

        return $result === null || $result['scratched'] !== [] ? null : $result;
    }

    /**
     * Counts the roughies of a race, each against the chance its odds alone gave it.
     *
     * @param array                  $saved  the row's tickets, decoded
     * @param array<int|string, int> $places the finishing places
     * @param int                    $placed how many of its top 3 finished in the first three
     */
    private static function addRoughies(array &$total, array $saved, array $places, int $placed): void
    {
        $in = 0;
        foreach ($saved['roughies'] as ['number' => $number, 'said' => $said, 'mark' => $mark]) {
            $hit = ($places[$number] ?? 99) <= 3;
            $in += $hit ? 1 : 0;
            $total['signs'][$mark] ??= self::NOTHING;
            self::add($total['signs'][$mark], ['hit' => $hit, 'chance' => $said]);
        }
        $total['races']++;
        $total['in']   += $in > 0 ? 1 : 0;
        $total['held'] += $placed + $in >= 3 ? 1 : 0;
    }

    /**
     * Counts which of the first three places of a race went outside our five, against the chance of that; and the runners outside its
     * first 3, each against the chance its odds alone gave it, by the signs that spoke for and against it. A race saved before
     * 2 January 2027 has the signs of its roughies only.
     *
     * @param array                  $saved  the row's tickets, decoded
     * @param array<int|string, int> $places the finishing places
     * @param list<list<int|string>> $went   who took each place from outside our five: score()
     */
    private static function addOutside(array &$total, array $saved, array $places, array $went): void
    {
        $orders   = self::winners($places)['trifecta']; // more than one after a dead heat
        $roughies = array_column($saved['roughies'], 'number');
        foreach ($saved['outside']['places'] as $i => $said) {
            self::add($total['places'][$i], ['hit' => $went[$i] !== [], 'chance' => $said['chance']]);
            $total['places'][$i]['named']   += array_intersect($went[$i], array_column($said['runners'], 'number')) === [] ? 0 : 1;
            $total['places'][$i]['roughie'] += $went[$i] !== [] || array_intersect(array_column($orders, $i), $roughies) === [] ? 0 : 1;
        }
        self::add($total['any'], ['hit' => array_filter($went) !== [], 'chance' => $saved['outside']['any']]);

        foreach ([...$saved['roughies'], ...$saved['outside']['runners'] ?? []] as $x) {
            $did = ['hit' => ($places[$x['number']] ?? 99) <= 3, 'chance' => $x['said']];
            self::add($total['runners'], $did);
            foreach (['for', 'against'] as $side) {
                foreach ($x[$side] as $sign) {
                    $total[$side][$sign] ??= self::NOTHING;
                    self::add($total[$side][$sign], $did);
                }
            }
        }
    }

    /**
     * The totals of the signs, the one furthest on its own side of the chances given first, as far as luck allows for; those with too few
     * runners to judge come last.
     *
     * @param array<string, array> $signs
     * @param int                  $side  1 = they speak for a runner, so they should come in more often than said; -1 = against it
     */
    private static function bySign(array $signs, int $side): array
    {
        $far = static fn (array $t) => $side * ($t['hits'] - $t['expected']) / sqrt($t['variance']);
        uasort($signs, static fn ($a, $b) => ($b['races'] >= self::MIN_RACES) <=> ($a['races'] >= self::MIN_RACES) ?: $far($b) <=> $far($a));

        return $signs;
    }

    /** Counts our own 3 of a race beside its first 3 by the odds. */
    private static function addOwn(array &$total, array $did): void
    {
        foreach ($did['changed'] ? ['all', 'changed'] : ['all'] as $in) {
            $total[$in]['races']++;
            foreach (['odds', 'own'] as $whose) {
                $total[$in][$whose]['hits']   += $did[$whose] === 3 ? 1 : 0;
                $total[$in][$whose]['placed'] += $did[$whose];
            }
        }
        $total['surer']  += $did['surer'];
        $total['spread'] += $did['surer'] ** 2;
    }

    /** No race with our own 3 yet: 'own' of build(). */
    public static function noOwn(): array
    {
        return ['all' => self::NO_RACES, 'changed' => self::NO_RACES, 'surer' => 0.0, 'spread' => 0.0];
    }

    /**
     * What our own 3 of a race and its first 3 by the odds did.
     *
     * @param array                  $race   the race as ExoticChances takes one
     * @param array                  $own    DogScore::of() of it
     * @param array<int|string, int> $places the finishing places by runner number
     *
     * @return array{odds: int, own: int, changed: bool, surer: float} odds and own = how many of each three finished in the first
     *     three; changed = the two differ; surer = how much likelier our own score made the order in which the race finished than
     *     the odds did, as a natural logarithm: .02 = 2% likelier. It says after far fewer races than the hits do whether the
     *     score is any good
     */
    public static function ownResult(array $race, array $own, array $places): array
    {
        $ours    = array_column($own['runners'], 'number');
        $theirs  = array_column([...array_filter($own['runners'], static fn ($x) => ! $x['new']), ...$own['out']], 'number');
        $placed  = static fn (array $three) => count(array_filter($three, static fn ($n) => ($places[$n] ?? 99) <= 3));
        $orders  = self::winners($places)['trifecta']; // more than one after a dead heat
        $chances = static fn (callable $order) => array_sum(array_map(static fn ($x) => $order(...$x), $orders));

        return [
            'odds'    => $placed($theirs),
            'own'     => $placed($ours),
            'changed' => $own['out'] !== [],
            'surer'   => log($chances(ExoticChances::orders($race, $own['push'])) / $chances(ExoticChances::orders($race))),
        ];
    }

    /** Is our own score better than the odds alone, by the orders in which the races finished? Answers as verdict(). */
    public static function ownVerdict(array $own): string
    {
        return self::judge($own['all']['races'], $own['surer'], $own['spread']);
    }

    /**
     * The AI's own top 3 (given in the chat of a race while it was open) beside our first 3, in the same races. Ours are those saved
     * with the tickets, from the last odds; the AI's are its last ones, from whenever it was asked.
     *
     * @param list<array>          $rows  RaceTicketModel::saved()
     * @param array<string, array> $picks RaceChatModel::picks()
     * @param array                $f     as for build(): only races listed() with these choices
     *
     * @return array{waiting: int, left: int, all: array, changed: array, models: array<string, array>, dangers: array, roughies: array, lead: int, spread: int, races: list<array>}
     *     waiting = races with picks of both and no result yet; left = not counted, also when one of the AI's picks was scratched before
     *     our tickets were saved; all, changed (the two threes differ) and models (by AI model, most races first) = races, and for 'ai'
     *     and 'ours' the sums of threeDid(); dangers and roughies = of the other runners the AI gave, and for roughies also of ours in the same
     *     races, how many finished in the first three (in) and how many there were (given); lead = how many more of its picks came in than of ours, spread = the same race by race,
     *     squared; races = one by one, newest first: the row, the two threes, where everyone finished who was in the first three, how many
     *     of each came in, the model, and how long before the start (minutes) it was asked
     */
    public static function againstAi(array $rows, array $picks, array $f): array
    {
        $none  = ['races' => 0, 'ai' => self::NO_THREE, 'ours' => self::NO_THREE];
        $other = ['ai' => ['in' => 0, 'given' => 0], 'ours' => ['in' => 0, 'given' => 0]];
        $total = ['waiting' => 0, 'left' => 0, 'all' => $none, 'changed' => $none, 'models' => [], 'dangers' => $other, 'roughies' => $other, 'lead' => 0, 'spread' => 0, 'races' => []];

        foreach ($rows as $row) {
            $ai = $picks[strtolower($row['race_id'])] ?? null;
            if ($ai === null || ! self::listed($row, $f)) {
                continue;
            }
            $result = self::result($row);
            $ran    = array_keys(json_decode($row['odds'], true));
            if ($result === null || array_diff($ai['picks'], $ran) !== []) {
                $row['status'] === null ? $total['waiting']++ : $total['left']++;
                continue;
            }
            $threes = ['ai' => $ai['picks'], 'ours' => array_column(array_slice(self::race($row, false)['runners'], 0, 3), 'number')];
            $did    = array_map(static fn ($three) => self::threeDid($three, $result['places']), $threes);

            $total['models'][$ai['model']] ??= $none;
            self::addThrees($total['all'], $did);
            self::addThrees($total['models'][$ai['model']], $did);
            if (array_diff($threes['ai'], $threes['ours']) !== []) {
                self::addThrees($total['changed'], $did);
            }

            $ours = array_column(json_decode($row['tickets'], true)['roughies'] ?? [], 'number');
            foreach (['dangers' => [], 'roughies' => $ours] as $what => $beside) {
                $given = array_intersect($ai[$what] ?? [], $ran);
                foreach ($given === [] ? [] : ['ai' => $given, 'ours' => $beside] as $whose => $numbers) {
                    $total[$what][$whose]['given'] += count($numbers);
                    $total[$what][$whose]['in']    += count(array_filter($numbers, static fn ($n) => ($result['places'][$n] ?? 99) <= 3));
                }
            }

            $lead             = $did['ai']['placed'] - $did['ours']['placed'];
            $total['lead']   += $lead;
            $total['spread'] += $lead ** 2;
            $total['races'][] = ['row' => $row, 'places' => array_filter($result['places'], static fn ($place) => $place <= 3), 'model' => $ai['model'],
                'placed' => array_map(static fn ($what) => $what['placed'], $did),
                'before' => intdiv(strtotime($row['race_start']) - strtotime($ai['at']), MINUTE)] + $threes;
        }
        uasort($total['models'], static fn ($a, $b) => $b['races'] <=> $a['races']);

        return $total;
    }

    /** Counts a race in which both threes were given. $did = threeDid() of 'ai' and of 'ours'. */
    private static function addThrees(array &$total, array $did): void
    {
        $total['races']++;
        foreach ($did as $whose => $what) {
            foreach ($what as $key => $n) {
                $total[$whose][$key] += $n;
            }
        }
    }

    /** Do the AI's picks come in more often than ours, by more than luck explains? better = the AI's, worse = ours; else as verdict(). */
    public static function aiVerdict(array $ai): string
    {
        return self::judge($ai['all']['races'], $ai['lead'], max(1, $ai['spread'])); // 0 = the same in every race: no difference
    }

    /**
     * What three picks did, likeliest first: hits = 1 when all three finished in the first three, quinella = 1 when the winning
     * quinella was among them, winner = 1 when the winner was, first = 1 when the first of them won, placed = how many of them
     * finished in the first three.
     *
     * @param array<int|string, int> $places the finishing places
     *
     * @return array{hits: int, quinella: int, winner: int, first: int, placed: int}
     */
    private static function threeDid(array $three, array $places): array
    {
        $took   = array_map(static fn ($n) => $places[$n] ?? 99, $three);
        $placed = count(array_filter($took, static fn ($place) => $place <= 3));
        $pairs  = array_filter(self::winners($places)['quinella'], static fn ($pair) => array_diff($pair, $three) === []);

        return ['hits' => (int) ($placed === 3), 'quinella' => (int) ($pairs !== []), 'winner' => (int) in_array(1, $took, true), 'first' => (int) ($took[0] === 1), 'placed' => $placed];
    }

    /** @param array $s one entry of score(), or its hit and chance only */
    private static function add(array &$total, array $s): void
    {
        $total['races']++;
        $total['hits']     += $s['hit'] ? 1 : 0;
        $total['expected'] += $s['chance'];
        $total['variance'] += $s['chance'] * (1 - $s['chance']);
        if (isset($s['back'])) {
            $total['paidRaces']++;
            $total['staked'] += $s['bets'];
            $total['back']   += $s['back'];
        }
    }

    /** The earlier and the later half of a bet's races, given newest first. */
    private static function halves(array $scores): array
    {
        $halves = [self::NOTHING, self::NOTHING];
        $later  = intdiv(count($scores), 2);
        foreach ($scores as $i => $s) {
            self::add($halves[$i < $later ? 1 : 0], $s);
        }

        return $halves;
    }

    /** The groups a race's bet counts in: group => [its place in the list, its label]. $days = how many days all the races span. */
    private static function groupsOf(array $row, array $s, float $days): array
    {
        $date = strtotime($row['race_date']);

        if ($days <= 14) {
            [$from, $period] = [$date, date('j M Y', $date)];
        } elseif ($days <= 182) {
            $from   = strtotime('-' . (date('N', $date) - 1) . ' days', $date); // Monday
            $period = date('j M', $from) . ' to ' . date('j M Y', strtotime('+6 days', $from));
        } else {
            [$from, $period] = [strtotime(date('Y-m-01', $date)), date('F Y', $date)];
        }

        return ['period' => [$from, $period]]
            + (isset($s['fit']) ? ['fit' => [array_search($s['fit'], array_keys(self::FITS), true), self::FITS[$s['fit']]['name']]] : []);
    }

    /** Every winning order of a result, by bet: one of each, more after a dead heat. A quinella is given one way round only. */
    private static function winners(array $places): array
    {
        $placed = array_keys(array_filter($places, static fn ($place) => $place <= 3));
        $won    = ['quinella' => [], 'trifecta' => []];
        foreach ($placed as $i => $x) {
            foreach ($placed as $j => $y) {
                if ($i === $j || $places[$x] > $places[$y]) {
                    continue; // not an order they can have finished in
                }
                if (($places[$x] < $places[$y] || $i < $j) && self::finished([$x, $y], $places)) {
                    $won['quinella'][] = [$x, $y];
                }
                foreach ($placed as $k => $z) {
                    if ($i !== $k && $j !== $k && $places[$y] <= $places[$z] && self::finished([$x, $y, $z], $places)) {
                        $won['trifecta'][] = [$x, $y, $z];
                    }
                }
            }
        }

        return $won;
    }

    /** Did these runners finish first, second (and third) in this order? After a dead heat more than one order did. */
    private static function finished(array $order, array $places): bool
    {
        foreach ($order as $i => $runner) {
            if ($places[$runner] > $i + 1) {
                return false;
            }
        }

        return true;
    }

    /** Is this finishing order on the ticket? $runners as ticket() gives them. */
    private static function holds(array $runners, string $bet, array $order): bool
    {
        if ($bet === 'quinella') {
            return in_array(self::combination($bet, $order), array_map(static fn ($pair) => self::combination($bet, $pair), $runners), true);
        }

        return in_array($order[0], $runners[0]) && in_array($order[1], $runners[1]) && in_array($order[2], $runners[2]);
    }
}
