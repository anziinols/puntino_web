<?php

use App\Libraries\ExoticChances;
use App\Libraries\TicketStats;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class TicketStatsTest extends CIUnitTestCase
{
    private const CHOICES = ['races' => 'all', 'bar' => 60, 'first3' => 20, 'quinella' => 'q3', 'trifecta' => 't24'];

    /** The tickets of the first tests: one size each, up to 3 pairs and 24 bets. */
    private const SMALL = ['q1', 'q3', 't6', 't12', 't24'];

    /** Odds of a race whose three likeliest have 27% for all of them to come in, and of one where they have 12%. */
    private const CLEAR = [4 => 1.6, 7 => 3.2, 2 => 9.0, 5 => 15.0, 8 => 21.0, 1 => 34.0];
    private const OPEN  = [4 => 3.0, 7 => 4.0, 2 => 5.0, 5 => 6.0, 8 => 8.0, 1 => 9.0];

    /** Bankers of a race: runner number => chance. */
    private const BANKERS = [4 => .92, 7 => .81];

    /** The tickets saved with a race, with these chances for the first three pairs, the other three together, and the trifectas of up to 6, 12, 24 and 60 bets. */
    private static function tickets(array $pairs = [.34, .17, .12], array $trifectas = [.24, .41, .58], array $bankers = self::BANKERS, float $more = .09, float $biggest = .66): string
    {
        return json_encode([
            'quinella' => [['chance' => $pairs[0], 'runners' => [7, 4]], ['chance' => $pairs[1], 'runners' => [4, 2]], ['chance' => $pairs[2], 'runners' => [7, 2]],
                ['chance' => $more / 3, 'runners' => [4, 5]], ['chance' => $more / 3, 'runners' => [7, 5]], ['chance' => $more / 3, 'runners' => [4, 8]]],
            'trifecta' => [
                6  => ['chance' => $trifectas[0], 'places' => [[4, 7, 2], [4, 7, 2], [4, 7, 2]], 'bets' => 6],
                12 => ['chance' => $trifectas[1], 'places' => [[4, 7], [4, 7, 2], [4, 7, 2, 5, 8]], 'bets' => 12],
                24 => ['chance' => $trifectas[2], 'places' => [[4, 7], [4, 7, 2, 5], [4, 7, 2, 5, 8, 1]], 'bets' => 24],
                60 => ['chance' => $biggest, 'places' => [[4, 7, 2], [4, 7, 2, 5, 8, 1], [4, 7, 2, 5, 8, 1]], 'bets' => 60],
            ],
            'bankers'  => array_map(static fn ($n, $p) => ['chance' => $p, 'number' => $n], array_keys($bankers), $bankers),
        ]);
    }

    /** A saved race as the database gives it. $places = runner number => finishing place. */
    private static function row(array $places, array $more = []): array
    {
        return $more + [
            'race_date' => '2026-12-27', 'discipline' => 'G', 'field' => '8', 'status' => 'resulted',
            'odds'      => json_encode(self::CLEAR),
            'tickets'   => self::tickets(),
            'result'    => json_encode(['places' => $places, 'scratched' => []]),
            'dividends' => null,
        ];
    }

    /** Which tickets of a race hit, or what each paid back. */
    private static function each(array $row, string $what, array $keys = self::SMALL, int $bar = 60): array
    {
        return array_map(static fn ($s) => $s[$what], array_intersect_key(TicketStats::score($row, $bar, 30), array_flip($keys)));
    }

    public function testATicketHitsWhenTheWinningBetIsOnItAndPaysItsDividend(): void
    {
        $row = self::row([4 => 1, 7 => 2, 8 => 3, 1 => 4], ['dividends' => json_encode(['quinella' => ['4-7' => 5.2], 'trifecta' => ['4-7-8' => 61.5]])]);

        $this->assertSame(['q1' => true, 'q3' => true, 't6' => false, 't12' => true, 't24' => true], self::each($row, 'hit')); // 8 is not in the box of 4, 7 and 2
        $this->assertSame(['q1' => 5.2, 'q3' => 5.2, 't6' => 0.0, 't12' => 61.5, 't24' => 61.5], self::each($row, 'back'));
        $this->assertSame(['q1' => 1, 'q3' => 3, 't6' => 6, 't12' => 12, 't24' => 24], self::each($row, 'bets'));
        $this->assertEqualsWithDelta(.63, TicketStats::score($row, 60, 30)['q3']['chance'], 1e-9);
    }

    public function testATicketGrowsUntilItReachesTheBar(): void
    {
        $saved = json_decode(self::tickets([.34, .17, .12], [.24, .41, .62], more: .09, biggest: .78), true); // 63% with three pairs, 72% with six
        $sizes = static fn (int $bar) => [TicketStats::ticket($saved, 'qgrow', $bar)['bets'], TicketStats::ticket($saved, 'tgrow', $bar)['bets']];

        $this->assertSame([[3, 24], [6, 60], [6, 60]], [$sizes(60), $sizes(70), $sizes(80)]); // the smallest that gets there; when none does, the biggest
        $this->assertSame([[true, true], [true, true], [false, false]], array_map(static fn ($bar) => [TicketStats::strong($saved, 'qgrow', $bar), TicketStats::strong($saved, 'tgrow', $bar)], [60, 70, 80]));
        $this->assertSame(TicketStats::ticket($saved, 't60', 60), TicketStats::ticket($saved, 'tgrow', 80));
        $this->assertSame([[4, 7], [4, 7, 2, 5], [4, 7, 2, 5, 8, 1]], TicketStats::ticket($saved, 'tgrow', 60)['runners']);
        $this->assertEqualsWithDelta(.72, TicketStats::ticket($saved, 'qgrow', 70)['chance'], 1e-9);
    }

    public function testATicketThatGrewHitsAndPaysAsTheOneItGrewInto(): void
    {
        // 2 won, 5 was second: only the ticket of 60 bets has 2 for first and 5 for second. Of the pairs none has them
        $row  = self::row([2 => 1, 5 => 2, 1 => 3], ['tickets' => self::tickets(biggest: .78), 'dividends' => json_encode(['quinella' => ['2-5' => 30.0], 'trifecta' => ['2-5-1' => 900.0]])]);
        $keys = ['q6', 'qgrow', 't24', 't60', 'tgrow'];
        $this->assertSame(['q6' => false, 'qgrow' => false, 't24' => false, 't60' => true, 'tgrow' => true], self::each($row, 'hit', $keys, 70));
        $this->assertSame(['q6' => 0.0, 'qgrow' => 0.0, 't24' => 0.0, 't60' => 900.0, 'tgrow' => 900.0], self::each($row, 'back', $keys, 70));

        // 7 and 5 are the fifth pair: at 60% the three pairs were enough, at 70% it had grown to six
        $row = self::row([5 => 1, 7 => 2, 4 => 3]);
        $this->assertSame([false, true, true], [...array_values(self::each($row, 'hit', ['qgrow'], 60)), ...array_values(self::each($row, 'hit', ['q6', 'qgrow'], 70))]);
        $this->assertSame([[['', '7,4', '7', false], ['', '4,2', '', false], ['', '7,2', '7', false]], 6], [self::lines($row, 'qgrow'), count(TicketStats::lines($row, 'qgrow', 70))]);
        $this->assertSame(['', '7,5', '7,5', true], self::lines($row, 'q6')[4]);
    }

    /** The races saved before there were six pairs and 60 bets. */
    public function testOlderRacesGetTheBiggerTicketsFromTheirSavedOdds(): void
    {
        $saved = json_decode(self::tickets(), true);
        unset($saved['trifecta'][60]);
        $saved['quinella'] = array_slice($saved['quinella'], 0, 3);
        $old  = self::row([], ['status' => null, 'result' => null, 'tickets' => json_encode($saved)]);
        $done = TicketStats::complete($old);
        $now  = json_decode($done['tickets'], true);
        $all  = ExoticChances::tickets(['discipline' => 'G', 'runners' => array_map(static fn ($n, $o) => ['number' => $n, 'odds' => $o], array_keys(self::CLEAR), self::CLEAR)]);

        $this->assertSame($saved['quinella'], array_slice($now['quinella'], 0, 3)); // what was saved stays as it is
        $this->assertSame([$saved['trifecta'][6], $saved['trifecta'][12], $saved['trifecta'][24]], [$now['trifecta'][6], $now['trifecta'][12], $now['trifecta'][24]]);
        $this->assertSame($saved['bankers'], $now['bankers']);
        $this->assertEquals(array_slice($all['quinella']['pairs'], 3), array_slice($now['quinella'], 3));
        $this->assertCount(6, $now['quinella']);
        $this->assertEquals($all['trifecta']['tickets'][60], $now['trifecta'][60]);
        $this->assertEquals(array_diff_key($old, ['tickets' => 0]), array_diff_key($done, ['tickets' => 0]));

        $this->assertSame($done, TicketStats::complete($done)); // nothing to add
        $this->assertSame($new = self::row([4 => 1]), TicketStats::complete($new));

        // One with roughies also gets the chances that the first three places go to none of our five, here to 1
        $rough   = self::rough()['roughies'];
        $outside = static fn (array $tickets) => json_decode(TicketStats::complete(['tickets' => json_encode($tickets + ['roughies' => $rough])] + $old)['tickets'], true)['outside'];
        $this->assertSame([[1], [1], [1]], array_map(static fn ($p) => array_column($p['runners'], 'number'), $outside($saved)['places']));
        $this->assertEqualsWithDelta([.2054, .0125, .0670, .1259], [$outside($saved)['any'], ...array_column($outside($saved)['places'], 'chance')], .0001); // worked out apart from this code, from every order of the race
        $this->assertArrayNotHasKey('runners', $outside($saved)); // what its race card said is not known any more
        $this->assertSame($outside($saved), $outside(json_decode(self::tickets(), true))); // also when it was saved with every ticket
        $this->assertSame($outside($saved), $outside(json_decode(self::tickets(), true) + ['third' => ['chance' => .9, 'runners' => []]])); // and with the chance for third place alone
        $this->assertSame($new = self::row([4 => 1], ['tickets' => json_encode(json_decode(self::tickets(), true) + self::rough())]), TicketStats::complete($new));
    }

    public function testATrifectaNeedsTheRightRunnerInEachPlaceAQuinellaDoesNot(): void
    {
        // 2 won: it is on the box and in the second best pair, but not among the first-place runners of the bigger tickets
        $this->assertSame(['q1' => false, 'q3' => true, 't6' => true, 't12' => false, 't24' => false], self::each(self::row([2 => 1, 4 => 2, 7 => 3]), 'hit'));
        $this->assertSame(['q1' => false, 'q3' => false, 't6' => false, 't12' => false, 't24' => false], self::each(self::row([1 => 1, 5 => 2, 8 => 3]), 'hit'));
    }

    public function testDeadHeatsPayEveryWinningBetOnTheTicket(): void
    {
        $second = self::row([4 => 1, 7 => 2, 2 => 2, 5 => 4], ['dividends' => json_encode(['quinella' => ['4-7' => 3.0, '2-4' => 4.0], 'trifecta' => ['4-7-2' => 10.0, '4-2-7' => 12.0]])]);
        $this->assertSame(['q1' => 3.0, 'q3' => 7.0, 't6' => 22.0, 't12' => 22.0, 't24' => 22.0], self::each($second, 'back'));

        $first = self::row([4 => 1, 7 => 1, 2 => 3], ['dividends' => json_encode(['quinella' => ['4-7' => 3.0], 'trifecta' => ['4-7-2' => 10.0, '7-4-2' => 12.0]])]);
        $this->assertSame(['q1' => 3.0, 'q3' => 3.0, 't6' => 22.0, 't12' => 22.0, 't24' => 22.0], self::each($first, 'back'));

        $third = self::row([4 => 1, 7 => 2, 8 => 3, 9 => 3], ['dividends' => json_encode(['quinella' => ['4-7' => 3.0], 'trifecta' => ['4-7-8' => 10.0, '4-7-9' => 90.0]])]);
        $this->assertSame(['q1' => 3.0, 'q3' => 3.0, 't6' => 0.0, 't12' => 10.0, 't24' => 10.0], self::each($third, 'back'));
    }

    /** The lines of a ticket, each as: label, runners, those that finished where it needed them, hit. */
    private static function lines(array $row, string $key): array
    {
        return array_map(static fn ($l) => [$l['label'], implode(',', $l['runners']), implode(',', $l['placed']), $l['hit']], TicketStats::lines($row, $key, 60));
    }

    public function testEachLineOfATicketIsSetAgainstTheResult(): void
    {
        $row = self::row([4 => 1, 2 => 2, 8 => 3, 7 => 4]);
        $this->assertSame([['', '7,4', '4', false], ['', '4,2', '4,2', true], ['', '7,2', '2', false]], self::lines($row, 'q3'));
        $this->assertSame([.34, .17, .12], array_column(TicketStats::lines($row, 'q3', 60), 'chance'));
        $this->assertSame([['', '7,4', '4', false]], self::lines($row, 'q1'));
        $this->assertSame([['Box', '4,7,2', '4,2', false]], self::lines($row, 't6'));
        $this->assertSame([['1st', '4,7', '4', true], ['2nd', '4,7,2', '2', true], ['3rd', '4,7,2,5,8', '8', true]], self::lines($row, 't12'));

        $this->assertSame([['1st', '4,7', '', false], ['2nd', '4,7,2', '4', true], ['3rd', '4,7,2,5,8', '7', true]], self::lines(self::row([2 => 1, 4 => 2, 7 => 3]), 't12'));

        // Not run yet, or not counted
        foreach ([['status' => null, 'result' => null], ['result' => json_encode(['places' => [4 => 1, 7 => 2, 2 => 3], 'scratched' => [5]])]] as $more) {
            $this->assertSame([['1st', '4,7', '', null], ['2nd', '4,7,2', '', null], ['3rd', '4,7,2,5,8', '', null]], self::lines(self::row([], $more), 't12'));
            $this->assertSame([null, null, null], array_column(TicketStats::lines(self::row([], $more), 'q3', 60), 'hit'));
        }
    }

    public function testAllLinesOfATrifectaHitOnlyWhenTheTicketDid(): void
    {
        $results = [
            [4 => 1, 7 => 2, 2 => 2], [4 => 1, 9 => 2, 7 => 2], [4 => 1, 7 => 1, 9 => 3], [4 => 1, 7 => 2, 8 => 3, 9 => 3], [9 => 1, 4 => 1, 7 => 1],
            [4 => 1, 7 => 2, 2 => 3], [2 => 1, 4 => 2, 7 => 3], [9 => 1, 10 => 2, 11 => 3], [7 => 1, 5 => 2, 1 => 3],
        ];
        foreach ($results as $places) {
            foreach (['t6', 't12', 't24', 't60', 'tgrow'] as $key) {
                $row = self::row($places);
                $this->assertSame(TicketStats::score($row, 60, 30)[$key]['hit'], ! in_array(false, array_column(TicketStats::lines($row, $key, 60), 'hit'), true), $key . json_encode($places));
            }
        }
    }

    public function testTheRunnersComeWithTheirChancesAndPlaces(): void
    {
        $runners = TicketStats::runners(self::row([4 => 1, 2 => 2, 8 => 3, 7 => 4]));

        $this->assertSame([4, 7, 2, 5, 8, 1], array_column($runners, 'number')); // likeliest first
        $this->assertSame([.92, .81], array_slice(array_column($runners, 'first3'), 0, 2)); // the bankers' saved chances
        $this->assertSame([true, true, false, false, false, false], array_column($runners, 'banker'));
        $this->assertSame([1, 4, 2, null, 3, null], array_column($runners, 'place'));
        $this->assertSame([true, false, true, false, true, false], array_column($runners, 'hit'));
        $this->assertSame([null], array_values(array_unique(array_column(TicketStats::runners(self::row([], ['status' => null, 'result' => null])), 'hit'))));
    }

    public function testTheTop3HitsOnlyWhenAllOfTheThreeLikeliestAreInTheFirstThree(): void
    {
        $hit = static fn (array $places, array $more = []) => TicketStats::score(self::row($places, $more), 60, 30)['top3']['hit'] ?? null; // the likeliest are 4, 7 and 2

        $this->assertTrue($hit([4 => 1, 7 => 2, 2 => 3]));
        $this->assertTrue($hit([2 => 1, 7 => 2, 4 => 3]));          // in any order
        $this->assertTrue($hit([7 => 1, 1 => 2, 2 => 3, 4 => 3]));  // a dead heat for third
        $this->assertFalse($hit([2 => 1, 1 => 2, 4 => 3, 7 => 4])); // two are not enough
        $this->assertFalse($hit([4 => 1, 1 => 2, 5 => 3, 7 => 4, 2 => 5]));
        $this->assertFalse($hit([1 => 1, 5 => 2, 8 => 3]));
        $this->assertNull($hit([], ['status' => null, 'result' => null]));
        $this->assertNull($hit([], ['result' => json_encode(['places' => [4 => 1, 7 => 2, 2 => 3], 'scratched' => [5]])]));
    }

    public function testTheTop3CountsWhereItsOwnChanceReachesItsBarOrInEveryRace(): void
    {
        $rows = [ // 27% for all three in the first two races, whatever their tickets and bankers, and 12% in the third
            self::row([4 => 1, 7 => 2, 2 => 3]),
            self::row([7 => 1, 1 => 2, 5 => 3, 4 => 4], ['tickets' => self::tickets([.2, .1, .1], [.1, .2, .3], []), 'discipline' => 'H']),
            self::row([4 => 1, 7 => 2, 2 => 3], ['odds' => json_encode(self::OPEN)]),
            self::row([], ['status' => null, 'result' => null]),
        ];
        $this->assertSame(0, TicketStats::build($rows, ['races' => 'strong', 'first3' => 30] + self::CHOICES)['tickets']['top3']['races']);
        $said = array_map(static fn ($r) => TicketStats::race($r)['top3'], $rows);

        foreach (['strong' => 2, 'all' => 3] as $races => $n) {
            $stats = TicketStats::build($rows, ['races' => $races] + self::CHOICES);
            $t     = $stats['tickets']['top3'];
            $this->assertSame([$n, $n - 1, 0], [$t['races'], $t['hits'], $t['paidRaces']]);
            $this->assertEqualsWithDelta(array_sum(array_slice($said, 0, $n)), $t['expected'], 1e-9);

            $this->assertSame([[$n - 1, $n]], array_map(static fn ($g) => [$g['top3']['hits'], $g['top3']['races']], $stats['groups']['period']));
            $this->assertSame($n, array_sum(array_column($stats['halves']['top3'], 'races')));
        }
    }

    public function testTheTop3IsCountedByItsFitWhereOneWasSaved(): void
    {
        $fit  = static fn (?string $mark) => ['tickets' => json_encode(json_decode(self::tickets(), true) + ($mark === null ? [] : ['fit' => ['score' => 1.0, 'mark' => $mark]]))];
        $hit  = [4 => 1, 7 => 2, 2 => 3];
        $miss = [4 => 1, 7 => 2, 8 => 3];
        $rows = [self::row($hit, $fit('poor')), self::row($miss, $fit('poor')), self::row($hit, $fit('good')), self::row($hit, $fit(null)), self::row([], ['status' => null, 'result' => null] + $fit('normal'))];

        $groups = TicketStats::build($rows, self::CHOICES)['groups']['fit'];
        $this->assertSame([['Good fit', 1, 1], ['Poor fit', 1, 2]], array_map(static fn ($g) => [$g['label'], $g['top3']['hits'], $g['top3']['races']], $groups)); // best first; without a fit or a result: not here
        $this->assertSame([['label', 'top3'], ['label', 'top3']], array_map(array_keys(...), $groups)); // the bets are not split by it
    }

    public function testTheRoughiesAreCountedByTheirSignsAgainstTheirOdds(): void
    {
        // The first 3 are 4, 7 and 2; the roughies 8, with poor signs, and 5, with good ones
        $rough = static fn (array $places, array $bankers = self::BANKERS, array $more = []) => self::row($places, $more + ['tickets' => json_encode(
            json_decode(self::tickets([.2, .1, .1], [.1, .2, .3], $bankers), true) + self::rough('good', 'poor'))]);
        $rows  = [
            $rough([4 => 1, 5 => 2, 8 => 3]),              // both came in, and with 4 they are the whole first three
            $rough([4 => 1, 7 => 2, 8 => 3, 5 => 4]),      // one did, with two of the first 3
            $rough([4 => 1, 7 => 2, 1 => 3], [], ['odds' => json_encode(self::OPEN)]), // neither; nothing strong in it
            $rough([8 => 1, 1 => 2, 4 => 3]),              // one did, but the second was none of the five
            self::row([4 => 1, 7 => 2, 5 => 3]),           // saved before there were roughies
            $rough([], more: ['status' => null, 'result' => null]),
            $rough([], more: ['result' => json_encode(['places' => [4 => 1, 7 => 2, 5 => 3], 'scratched' => [8]])]),
        ];
        $count = static fn (array $stats) => [$stats['races'], $stats['in'], $stats['held'], array_map(static fn ($t) => [$t['hits'], $t['races']], $stats['signs'])];

        $all = TicketStats::build($rows, self::CHOICES)['roughies'];
        $this->assertSame([4, 3, 2, ['good' => [1, 4], 'poor' => [3, 4]]], $count($all));
        $this->assertEqualsWithDelta([4 * .25, 4 * .22], array_column($all['signs'], 'expected'), 1e-9); // set against the odds, not against the chance with the signs
        $this->assertSame([3, 3, 2, ['good' => [1, 3], 'poor' => [3, 3]]], $count(TicketStats::build($rows, ['races' => 'strong'] + self::CHOICES)['roughies'])); // the races on the page: here those with a strong first 3
    }

    /** What is saved with a race since it has roughies, here 5 and 8 with these marks: only 1 is then outside our five. */
    private static function rough(string $five = 'normal', string $eight = 'normal'): array
    {
        return [
            'roughies' => [['chance' => .3, 'said' => .25, 'number' => 5, 'mark' => $five, 'for' => [], 'against' => []], ['chance' => .2, 'said' => .22, 'number' => 8, 'mark' => $eight, 'for' => [], 'against' => []]],
            'outside'  => ['any' => .5, 'places' => array_map(static fn ($p) => ['chance' => $p, 'runners' => [['number' => 1, 'chance' => $p]]], [.1, .2, .3]), 'runners' => []],
        ];
    }

    public function testOurOwnThreeAreCountedBesideTheFirst3OfTheOdds(): void
    {
        // The first 3 by the odds are 4, 7 and 2. Our own have 5 instead of 2
        $push = [4 => 0, 7 => .05, 2 => -.1, 5 => .2, 8 => 0, 1 => -.2];
        $with = static fn (array $places, array $ours = [4, 5, 7], array $more = []) => self::row($places, $more + ['tickets' => json_encode(json_decode(self::tickets(), true) + ['own' => [
            'chance' => .3, 'push' => $push, 'runners' => array_map(static fn ($n) => ['number' => $n, 'chance' => .5, 'said' => .5, 'new' => $n === 5, 'for' => [], 'against' => []], $ours),
            'out'    => in_array(5, $ours, true) ? [['number' => 2, 'against' => []]] : []]])]);
        $rows = [
            $with([4 => 1, 7 => 2, 5 => 3]),            // ours are right, the odds had two of them
            $with([7 => 1, 4 => 2, 2 => 3]),            // the other way round
            $with([5 => 1, 8 => 2, 1 => 3]),            // ours had one, the odds none
            $with([4 => 1, 7 => 2, 2 => 3], [7, 2, 4]), // the same three
            self::row([4 => 1, 7 => 2, 5 => 3]),        // no UK greyhounds
            $with([], more: ['status' => null, 'result' => null]),
            $with([], more: ['result' => json_encode(['places' => [4 => 1, 7 => 2, 5 => 3], 'scratched' => [8]])]),
        ];
        $own = TicketStats::build($rows, self::CHOICES)['own'];

        $this->assertSame(['races' => 4, 'odds' => ['hits' => 2, 'placed' => 8], 'own' => ['hits' => 2, 'placed' => 9]], $own['all']);
        $this->assertSame(['races' => 3, 'odds' => ['hits' => 1, 'placed' => 5], 'own' => ['hits' => 1, 'placed' => 6]], $own['changed']);

        // How much likelier our own score made these orders than the odds did
        $race   = ['discipline' => 'G', 'runners' => array_map(static fn ($n, $o) => ['number' => $n, 'odds' => $o], array_keys(self::CLEAR), self::CLEAR)];
        $surer  = static fn (int ...$order) => log(ExoticChances::orders($race, $push)(...$order) / ExoticChances::orders($race)(...$order));
        $orders = [$surer(4, 7, 5), $surer(7, 4, 2), $surer(5, 8, 1), $surer(4, 7, 2)];
        $this->assertEqualsWithDelta([array_sum($orders), array_sum(array_map(static fn ($x) => $x ** 2, $orders))], [$own['surer'], $own['spread']], 1e-9);
        $this->assertGreaterThan(0, $orders[0]);
        $this->assertLessThan(0, $orders[1]);

        // After a dead heat every order that won counts
        $heat = TicketStats::build([$with([4 => 1, 7 => 2, 5 => 3, 2 => 3])], self::CHOICES)['own'];
        $both = static fn (callable $order) => $order(4, 7, 5) + $order(4, 7, 2);
        $this->assertEqualsWithDelta(log($both(ExoticChances::orders($race, $push)) / $both(ExoticChances::orders($race))), $heat['surer'], 1e-9);
        $this->assertSame([3, 3], [$heat['all']['odds']['placed'], $heat['all']['own']['placed']]);

        // Only the races the page is about: here those with a strong ticket or first 3
        $this->assertSame(0, TicketStats::build([$with([4 => 1, 7 => 2, 5 => 3], more: ['odds' => json_encode(self::OPEN)])], ['races' => 'strong', 'bar' => 80] + self::CHOICES)['own']['all']['races']);
    }

    /** A race whose picks went by our own formula too is counted with those picks, whatever the odds alone would have had. */
    public function testASavedRaceKeepsTheWayItsPicksWereMade(): void
    {
        $push = [4 => 0, 7 => 0, 2 => -.4, 5 => .4, 8 => 0, 1 => 0];
        $own  = static fn (array $more) => ['own' => $more + ['chance' => .3, 'push' => $push, 'out' => [['number' => 2, 'against' => []]],
            'runners' => array_map(static fn ($n) => ['number' => $n, 'chance' => .5, 'said' => .5, 'new' => $n === 5, 'for' => [], 'against' => []], [4, 7, 5])]];
        $with = static fn (array $more) => self::row([4 => 1, 7 => 2, 5 => 3], ['tickets' => json_encode(json_decode(self::tickets(), true) + $own($more))]);

        [$mixed, $beside] = [$with(['picks' => true]), $with([])]; // the second is from the evening on which they only stood beside the picks
        $this->assertSame([[4, 7, 5], [4, 7, 2]], array_map(static fn ($r) => array_slice(array_column(TicketStats::runners($r), 'number'), 0, 3), [$mixed, $beside]));
        $this->assertSame([true, false], array_map(static fn ($r) => TicketStats::score($r, 60, 30)['top3']['hit'], [$mixed, $beside]));
        $this->assertSame(['123', '1203'], array_map(static fn ($r) => TicketStats::score($r, 60, 30)['top3']['finish'], [$mixed, $beside]));
        $this->assertArrayHasKey('said', TicketStats::runners($mixed)[0]);

        // Set against the odds alone both say the same
        [$a, $b] = array_map(static fn ($r) => TicketStats::build([$r], self::CHOICES)['own'], [$mixed, $beside]);
        $this->assertSame($a, $b);
        $this->assertSame([0, 1], [$a['all']['odds']['hits'], $a['all']['own']['hits']]);
    }

    public function testOurOwnScoreIsJudgedByTheOrdersInWhichTheRacesFinished(): void
    {
        $own = static fn (int $races, float $each) => ['all' => ['races' => $races], 'surer' => $races * $each, 'spread' => $races * .16 ** 2]; // as wide apart as in the past test

        $this->assertSame(['few', 'same', 'better', 'worse'], [TicketStats::ownVerdict($own(29, .2)), TicketStats::ownVerdict($own(300, .02)), TicketStats::ownVerdict($own(700, .02)), TicketStats::ownVerdict($own(700, -.02))]);
    }

    public function testEachPlaceOutsideOurFiveIsCountedAgainstItsChance(): void
    {
        $with = static fn (array $places) => self::row($places, ['tickets' => json_encode(json_decode(self::tickets(), true) + self::rough())]);
        $rows = [
            $with([4 => 1, 7 => 2, 1 => 3]),
            $with([4 => 1, 7 => 2, 8 => 3, 1 => 4]),
            $with([1 => 1, 4 => 2, 7 => 3]),         // it won: the others stayed with our five
            $with([4 => 1, 7 => 2, 1 => 2]),         // a dead heat for second: both can be called third
            $with([4 => 1, 7 => 2, 2 => 3, 1 => 3]), // one for third
            $with([4 => 1, 7 => 1, 1 => 3]),         // one for first
            self::row([4 => 1, 7 => 2, 1 => 3]),     // saved before there were roughies
        ];

        $this->assertSame([[[], [], [1]], [[], [], []], [[1], [], []], [[], [1], [1]], [[], [], [1]], [[], [], [1]], null], array_map(static fn ($r) => TicketStats::score($r, 60, 30)['top3']['outside'], $rows));
        ['places' => $places, 'any' => $any] = TicketStats::build($rows, self::CHOICES)['outside'];
        $this->assertSame([[1, 6], [1, 6], [4, 6], [5, 6]], array_map(static fn ($t) => [$t['hits'], $t['races']], [...$places, $any]));
        $this->assertEqualsWithDelta([6 * .1, 6 * .2, 6 * .3, 6 * .5], array_column([...$places, $any], 'expected'), 1e-9);
        $this->assertSame([[1, 0], [1, 0], [4, 1]], array_map(static fn ($t) => [$t['named'], $t['roughie']], $places)); // 1 was named each time; 8, a roughie, was third once
    }

    public function testTheSignsOfTheRunnersOutsideTheFirst3AreCountedAgainstTheirOdds(): void
    {
        // 5 and 8 are the roughies, 1 and 3 the others; 3 has no sign
        $x    = static fn (int $number, float $said, array $for, array $against) => ['number' => $number, 'chance' => .9, 'said' => $said, 'mark' => 'normal', 'for' => $for, 'against' => $against];
        $with = static fn (array $places, array $others) => self::row($places, ['tickets' => json_encode(['roughies' => [$x(5, .3, ['trap 1'], []), $x(8, .2, [], ['drawn wide'])], 'outside' => $others + self::rough()['outside']]
            + json_decode(self::tickets(), true))]);
        $one  = $with([4 => 1, 1 => 2, 5 => 3], ['runners' => [$x(1, .1, ['trap 1', 'drawn inside'], ['drawn wide']), $x(3, .1, [], [])]]);
        $old  = $with([4 => 1, 7 => 2, 8 => 3], []); // saved with the roughies only
        $old['tickets'] = json_encode(['outside' => array_diff_key(self::rough()['outside'], ['runners' => 0])] + json_decode($old['tickets'], true));

        $count = static fn (array $t) => [$t['hits'], $t['races'], round($t['expected'], 9)];
        $all   = TicketStats::build([$one, $old], self::CHOICES)['outside'];
        $this->assertSame([3, 6, 1.2], $count($all['runners']));
        $this->assertEquals(['trap 1' => [2, 3, .7], 'drawn inside' => [1, 1, .1]], array_map($count, $all['for']));
        $this->assertSame(['drawn wide' => [2, 3, .5]], array_map($count, $all['against']));

        // The sign furthest on its own side first, those with too few runners to judge last, however well they did
        $many = static fn (string $side, array $signs) => array_keys(TicketStats::build(array_merge(...array_map(static fn ($sign, $did) => array_map(
            static fn ($i) => $with($i < $did[0] ? [4 => 1, 7 => 2, 1 => 3] : [4 => 1, 7 => 2, 2 => 3], ['runners' => [$x(1, .3, $side === 'for' ? [$sign] : [], $side === 'for' ? [] : [$sign])]]), range(0, $did[1] - 1)), array_keys($signs), $signs)), self::CHOICES)['outside'][$side]);
        $signs = ['a' => [5, 30], 'b' => [20, 30], 'c' => [10, 30], 'few' => [3, 3]];
        $this->assertSame(['b', 'c', 'a', 'few'], array_values(array_diff($many('for', $signs), ['trap 1'])));
        $this->assertSame(['a', 'c', 'b', 'few'], array_values(array_diff($many('against', $signs), ['drawn wide'])));
    }

    public function testWithoutItsDividendWhatATicketPaidIsNotKnown(): void
    {
        $this->assertSame(array_fill_keys(array_keys(TicketStats::TICKETS), null), self::each(self::row([4 => 1, 7 => 2, 2 => 3]), 'back', array_keys(TicketStats::TICKETS)));

        // Only the quinella's is known, and not that of the pair that won: a miss paid nothing, a hit is unknown
        $row = self::row([4 => 1, 2 => 2, 7 => 3], ['dividends' => json_encode(['quinella' => ['4-7' => 3.0]])]);
        $this->assertSame(['q1' => 0.0, 'q3' => null, 't6' => null, 't12' => null, 't24' => null], self::each($row, 'back'));
    }

    public function testRacesWithoutAResultOrWithALateScratchingAreNotCounted(): void
    {
        $rows = [
            self::row([4 => 1, 7 => 2, 2 => 3]),
            self::row([], ['status' => null, 'result' => null]),
            self::row([], ['status' => 'abandoned', 'result' => null]),
            self::row([], ['status' => 'unavailable', 'result' => null]),
            self::row([], ['result' => json_encode(['places' => [4 => 1, 7 => 2, 2 => 3], 'scratched' => [5]])]),
        ];

        $this->assertNull(TicketStats::score($rows[4], 60, 30));
        $stats = TicketStats::build($rows, self::CHOICES);
        $this->assertSame([1, 3, 1], [$stats['waiting'], $stats['left'], $stats['tickets']['q1']['races']]);
    }

    public function testATicketIsStrongWhenItsOwnChanceReachesTheBar(): void
    {
        $saved  = json_decode(self::tickets([.34, .17, .1899], [.36, .61, .7999], more: .06, biggest: .81), true); // the three pairs have 69.99% together, all six 75.99%
        $strong = static fn (int $bar) => array_values(array_filter(array_keys(TicketStats::TICKETS), static fn ($key) => TicketStats::strong($saved, $key, $bar)));

        $this->assertSame(['q1', 'q3', 'q6', 'qgrow', 't12', 't24', 't60', 'tgrow'], $strong(60)); // the best pair goes by the three pairs
        $this->assertSame(['q6', 'qgrow', 't24', 't60', 'tgrow'], $strong(70));                    // 69.99% is shown as 69%
        $this->assertSame(['t60', 'tgrow'], $strong(80));
        $this->assertTrue(TicketStats::strong(json_decode(self::tickets([.4, .2, .1]), true), 'q3', 70)); // adds up to just under .7 in floating point
    }

    public function testATicketCountsOnlyInTheRacesWhereItWasStrong(): void
    {
        $rows  = [self::row([4 => 1, 7 => 2, 2 => 3]), self::row([4 => 1, 7 => 2, 2 => 3], ['tickets' => self::tickets([.30, .15, .10], [.36, .61, .74])]), self::row([1 => 1, 7 => 2, 2 => 3])];
        $races = static fn (string $which, int $bar) => array_map(static fn ($t) => $t['races'], TicketStats::build($rows, ['races' => $which, 'bar' => $bar] + self::CHOICES)['tickets']);

        // With six pairs 72, 64 and 72%, with 60 bets 66%
        $this->assertSame(['q1' => 2, 'q3' => 2, 'q6' => 3, 'qgrow' => 3, 't6' => 0, 't12' => 1, 't24' => 1, 't60' => 3, 'tgrow' => 3, 'top3' => 3], $races('strong', 60));
        $this->assertSame(['q1' => 0, 'q3' => 0, 'q6' => 2, 'qgrow' => 2, 't6' => 0, 't12' => 0, 't24' => 1, 't60' => 0, 'tgrow' => 1, 'top3' => 3], $races('strong', 70));
        $this->assertSame([3], array_values(array_unique($races('all', 70))));
    }

    public function testThePageListsTheRacesWithAStrongChosenTicketOrAStrongFirst3(): void
    {
        $waiting = static fn (string $tickets, array $odds) => self::row([], ['status' => null, 'result' => null, 'tickets' => $tickets, 'odds' => json_encode($odds)]);
        $weak    = self::tickets([.2, .1, .1], [.1, .2, .3]); // a banker alone does not count
        $rows    = [$waiting(self::tickets([.34, .17, .20], [.36, .61, .74], [], biggest: .79), self::OPEN), $waiting($weak, self::CLEAR), $waiting($weak, self::OPEN)]; // a strong ticket, a strong first 3, neither
        $listed  = static fn (array $f) => array_map(static fn ($r) => TicketStats::listed($r, $f + ['races' => 'strong'] + self::CHOICES), $rows);

        $this->assertSame([true, true, false], $listed([]));
        $this->assertSame([true, true, false], $listed(['trifecta' => 't6']));                // for its quinella
        $this->assertSame([true, true, false], $listed(['bar' => 70]));                       // 71% and 74%
        $this->assertSame([true, true, false], $listed(['bar' => 70, 'trifecta' => 't12']));
        $this->assertSame([false, true, false], $listed(['bar' => 80]));
        $this->assertSame([true, false, false], $listed(['first3' => 30]));                   // 27% is not enough
        $this->assertSame([true, true, true], $listed(['races' => 'all', 'bar' => 80]));
        $this->assertSame([2, 3], [TicketStats::build($rows, ['races' => 'strong'] + self::CHOICES)['waiting'], TicketStats::build($rows, self::CHOICES)['waiting']]);
    }

    public function testTotalsAndGroupsOfTheChosenTickets(): void
    {
        $won   = json_encode(['quinella' => ['4-7' => 6.0], 'trifecta' => ['4-7-2' => 40.0]]);
        $rows  = [ // newest first
            self::row([4 => 1, 7 => 2, 2 => 3], ['dividends' => $won]),
            self::row([1 => 1, 5 => 2, 8 => 3], ['dividends' => $won, 'field' => '12', 'discipline' => 'T']),
            self::row([4 => 1, 7 => 2, 2 => 3], ['race_date' => '2026-12-26']),
        ];
        $stats = TicketStats::build($rows, self::CHOICES);
        $t     = $stats['tickets']['q3'];

        $this->assertSame([3, 2, 2, 6, 6.0], [$t['races'], $t['hits'], $t['paidRaces'], $t['staked'], $t['back']]); // $6 back on two races of 3 bets each
        $this->assertEqualsWithDelta([1.89, 3 * .63 * .37], [$t['expected'], $t['variance']], 1e-9);

        $this->assertSame([['27 Dec 2026', '1/2', '1/2'], ['26 Dec 2026', '1/1', '1/1']], array_map(static fn ($g) => [$g['label'], $g['q3']['hits'] . '/' . $g['q3']['races'], $g['t24']['hits'] . '/' . $g['t24']['races']], $stats['groups']['period']));

        // The earlier half has the one race more
        $this->assertSame([[2, 1], [1, 1]], array_map(static fn ($h) => [$h['races'], $h['hits']], $stats['halves']['q3']));
    }

    public function testAllSizesOfABetCanBeBrokenDownSideBySide(): void
    {
        $rows  = [self::row([4 => 1, 7 => 2, 8 => 3]), self::row([], ['status' => null, 'result' => null])];
        $keys  = static fn (array $f) => array_keys(TicketStats::build($rows, $f + self::CHOICES)['halves']);

        $this->assertSame(['q3', 't24', 'top3'], TicketStats::shown(self::CHOICES));
        $this->assertSame(['q3', 't24', 'top3'], $keys([]));
        $this->assertSame(['q1', 'q3', 'q6', 't24', 'top3'], $keys(['quinella' => 'all'])); // each size once: one that grows is one of them
        $this->assertSame(['q1', 'q3', 'q6', 't6', 't12', 't24', 't60', 'top3'], $keys(['quinella' => 'all', 'trifecta' => 'all']));
        $this->assertSame(['qgrow', 'tgrow', 'top3'], $keys(['quinella' => 'qgrow', 'trifecta' => 'tgrow']));
        $this->assertSame(['Quinella' => 'q3', 'Trifecta' => 't24'], TicketStats::headings(self::CHOICES));
        $this->assertSame(['Quinella: best pair' => 'q1', 'Quinella: best 3 pairs' => 'q3', 'Quinella: best 6 pairs' => 'q6', 'Trifecta' => 'tgrow'], TicketStats::headings(['quinella' => 'all', 'trifecta' => 'tgrow'] + self::CHOICES));

        // All of them are looked at for a strong one too: 75% with 24 bets
        $row = self::row([], ['status' => null, 'result' => null, 'odds' => json_encode(self::OPEN), 'tickets' => self::tickets([.2, .1, .1], [.1, .2, .75], [], biggest: .76)]);
        $this->assertSame([false, true, true], array_map(static fn ($trifecta) => TicketStats::listed($row, ['races' => 'strong', 'bar' => 70, 'trifecta' => $trifecta] + self::CHOICES), ['t12', 'all', 'tgrow']));
    }

    public function testTheCountedRacesComeWithWhereEveryChoiceFinished(): void
    {
        $rows    = [self::row([4 => 1, 7 => 2, 8 => 3, 1 => 4]), self::row([], ['status' => null, 'result' => null]), self::row([1 => 1, 2 => 2, 5 => 2], ['tickets' => self::tickets([.1, .1, .1], [.1, .1, .1], [])])];
        $counted = TicketStats::build($rows, ['races' => 'strong', 'bar' => 80] + self::CHOICES)['counted']; // whatever the choices

        $this->assertSame([$rows[0], $rows[2]], array_column($counted, 0));
        $this->assertSame(['12003', '002201'], array_map(static fn ($c) => $c[1]['top3']['finish'], $counted)); // the choices are 4, 7, 2, 5, 8 and 1
    }

    public function testPeriodsAreDaysThenWeeksThenMonths(): void
    {
        $labels = static fn (string ...$dates) => array_column(TicketStats::build(array_map(static fn ($d) => self::row([4 => 1, 7 => 2, 2 => 3], ['race_date' => $d]), $dates), self::CHOICES)['groups']['period'], 'label');

        $this->assertSame(['27 Dec 2026', '13 Dec 2026'], $labels('2026-12-27', '2026-12-13'));
        $this->assertSame(['21 Dec to 27 Dec 2026', '7 Dec to 13 Dec 2026'], $labels('2026-12-27', '2026-12-21', '2026-12-12'));
        $this->assertSame(['28 Dec to 3 Jan 2027'], array_slice($labels('2027-01-03', '2026-12-28', '2026-12-01'), 0, 1));
        $this->assertSame(['December 2026', 'June 2026', 'December 2025'], $labels('2026-12-27', '2026-06-30', '2026-06-01', '2025-12-31'));
        $this->assertSame(['27 Dec 2026', '26 Dec 2026'], $labels('2026-12-26', '2026-12-27')); // by date, also when a race of an older date started later
    }

    public function testHitsAreJudgedAgainstTheChancesAndOnlyWithEnoughRaces(): void
    {
        $t = static fn (int $races, int $hits, float $p = .5): array => ['races' => $races, 'hits' => $hits, 'expected' => $races * $p, 'variance' => $races * $p * (1 - $p)];

        $this->assertSame('few', TicketStats::verdict($t(29, 29)));
        $this->assertSame(['same', 'better', 'worse'], [TicketStats::verdict($t(100, 64)), TicketStats::verdict($t(100, 65)), TicketStats::verdict($t(100, 35))]); // three deviations = 15 hits

        $this->assertSame(['few', 'few'], [TicketStats::change($t(0, 0), $t(0, 0)), TicketStats::change($t(200, 100), $t(29, 29))]);
        $this->assertSame(['same', 'better', 'worse'], [TicketStats::change($t(100, 40), $t(100, 60)), TicketStats::change($t(100, 39), $t(100, 61)), TicketStats::change($t(100, 61), $t(100, 39))]);
        $this->assertSame('same', TicketStats::change($t(100, 40, .4), $t(100, 60, .6))); // more hits, but from easier races
    }

    public function testTheSignsOfTheRoughiesAreListedBestFirst(): void
    {
        $with = static fn (string ...$marks) => self::row([4 => 1, 7 => 2, 2 => 3], ['tickets' => json_encode(json_decode(self::tickets(), true) + self::rough(...$marks))]);

        $this->assertSame(['good', 'normal', 'poor'], array_keys(TicketStats::build([$with('poor', 'normal'), $with('poor', 'good')], self::CHOICES)['roughies']['signs']));
        $this->assertSame(array_keys(TicketStats::SIGNS), array_keys(TicketStats::FITS));
    }

    public function testNothingSavedGivesEmptyTotals(): void
    {
        $stats = TicketStats::build([], self::CHOICES);

        $this->assertSame([0, 0, 0], [$stats['waiting'], $stats['left'], $stats['tickets']['t24']['races']]);
        $this->assertSame(['period' => [], 'fit' => []], $stats['groups']);
        $this->assertSame(['signs' => [], 'races' => 0, 'in' => 0, 'held' => 0], $stats['roughies']);
        $this->assertSame([0, 0, 0, 0, 0, [], []], [...array_column($stats['outside']['places'], 'races'), $stats['outside']['any']['races'], $stats['outside']['runners']['races'], $stats['outside']['for'], $stats['outside']['against']]);
        $this->assertSame([0, 0, 'few'], [$stats['own']['all']['races'], $stats['own']['changed']['races'], TicketStats::ownVerdict($stats['own'])]);
        $this->assertSame('few', TicketStats::change(...$stats['halves']['t24']));
    }

    public function testAQuinellaIsTheSameBetEitherWayRound(): void
    {
        $this->assertSame(['9-10', '9-10', '10-9-2'], [TicketStats::combination('quinella', ['10', '9']), TicketStats::combination('quinella', [9, 10]), TicketStats::combination('trifecta', [10, 9, 2])]);
    }

    public function testTheAisPicksAreSetAgainstOurFirst3InTheSameRaces(): void
    {
        $race = static fn (string $id, array $places, array $more = []) => self::row($places, $more + ['race_id' => $id, 'race_start' => '2026-12-27 03:00:00', 'meeting' => 'Sandown', 'race_title' => 'R5']);
        $ours = array_column(array_slice(TicketStats::race($race('x', []))['runners'], 0, 3), 'number');
        $rest = array_values(array_diff(array_keys(self::CLEAR), $ours));
        $ai   = [$rest[0], $ours[0], $ours[1]]; // one of them is not ours
        $pick = static fn (array $three, string $model = 'a/one') => ['picks' => $three, 'model' => $model, 'at' => '2026-12-27 02:48:00'];
        $rows = [
            $race('same', array_combine($ours, [1, 2, 3])),
            $race('theirs', array_combine($ai, [1, 2, 3])),
            $race('ours', array_combine($ours, [2, 1, 3]) + [$rest[0] => 4]),
            $race('open', [], ['status' => null, 'result' => null]),
            $race('gone', array_combine($ours, [1, 2, 3])), // one of the AI's picks was no longer in the race
            $race('none', array_combine($ours, [1, 2, 3])),
        ];
        $picks = ['same' => $pick($ours), 'theirs' => $pick($ai), 'ours' => $pick($ai, 'b/two'), 'open' => $pick($ai), 'gone' => $pick([99, $ours[0], $ours[1]])];
        $all   = ['races' => 'all', 'bar' => 70, 'first3' => 30, 'quinella' => 'qgrow', 'trifecta' => 'tgrow'];
        $got   = TicketStats::againstAi($rows, $picks, $all);

        $this->assertSame([1, 1, 3, 2], [$got['waiting'], $got['left'], $got['all']['races'], $got['changed']['races']]);
        $this->assertSame(['hits' => 2, 'quinella' => 3, 'winner' => 3, 'first' => 2, 'placed' => 8], $got['all']['ai']);
        $this->assertSame(['hits' => 2, 'quinella' => 2, 'winner' => 2, 'first' => 1, 'placed' => 8], $got['all']['ours']);
        $this->assertSame([1, 1], [$got['changed']['ai']['hits'], $got['changed']['ours']['hits']]);
        $this->assertSame(['a/one' => 2, 'b/two' => 1], array_map(static fn ($t) => $t['races'], $got['models']));
        $this->assertSame([0, 2, 'few'], [$got['lead'], $got['spread'], TicketStats::aiVerdict($got)]);
        $this->assertSame([0, 0], [$got['dangers']['ai']['given'], $got['roughies']['ours']['given']]); // from before it was asked for them
        $this->assertSame([12, ['ai' => 3, 'ours' => 2], $ai], [$got['races'][1]['before'], $got['races'][1]['placed'], $got['races'][1]['ai']]);

        // Its dangers and roughies, one by one; ours beside its roughies only in the races where it gave any. Ours are 5 and 8 here
        $rough = ['tickets' => json_encode(json_decode(self::tickets(), true) + self::rough())];
        $won   = [5 => 1, $ours[0] => 2, 1 => 3];
        $got   = TicketStats::againstAi([$race('both', $won, $rough), $race('danger', $won, $rough), $race('gone', $won, $rough)], [
            'both'   => ['dangers' => [5], 'roughies' => [1, 8]] + $pick($ours),
            'danger' => ['dangers' => [8, 5], 'roughies' => []] + $pick($ours),
            'gone'   => ['dangers' => [99], 'roughies' => [99]] + $pick($ours), // scratched before our tickets were saved
        ], $all);
        $this->assertSame(['ai' => ['in' => 2, 'given' => 3], 'ours' => ['in' => 0, 'given' => 0]], $got['dangers']);
        $this->assertSame(['ai' => ['in' => 1, 'given' => 2], 'ours' => ['in' => 1, 'given' => 2]], $got['roughies']);

        $verdict = static fn (int $races, int $lead, int $spread) => TicketStats::aiVerdict(['all' => ['races' => $races], 'lead' => $lead, 'spread' => $spread]);
        $this->assertSame(['same', 'same', 'better', 'worse'], [$verdict(40, 0, 0), $verdict(40, 5, 20), $verdict(40, 20, 20), $verdict(40, -20, 20)]);
    }
}
