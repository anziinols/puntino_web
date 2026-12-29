<?php

use App\Libraries\ExoticChances;
use App\Libraries\TicketPatterns;
use App\Libraries\TicketStats;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal Past races made here, but for the test of the real file.
 */
final class TicketPatternsTest extends CIUnitTestCase
{
    private const CHOICES = ['races' => 'all', 'bar' => 70, 'first3' => 30, 'discipline' => '', 'quinella' => 'q3', 'trifecta' => 't24'];

    /** A past race, but for what a test says of it. */
    private const RACE = ['type' => 'G', 'country' => 'UK', 'track' => 'Harlow', 'number' => 1, 'hour' => 1, 'runners' => 8, 'favourite' => 2.5, 'fourth' => 9, 'bankers' => 0, 'finish' => '123'];

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'past');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        parent::tearDown();
    }

    /**
     * The patterns with these past races.
     *
     * @param list<array{0: int, 1: float, 2: int, 3: array}> $races how many alike, the chance of every ticket, how many of them
     *                                                               hit (every ticket together), and what is not as in RACE
     */
    private function patterns(array $races, array $f = [], array $counted = []): array
    {
        $lines = [];
        foreach ($races as [$n, $chance, $hits, $more]) {
            for ($i = 0; $i < $n; $i++) {
                $lines[] = [...array_values(array_replace(self::RACE, $more)), ...array_fill(0, 8, (int) round(10000 * $chance)), str_repeat($i < $hits ? '1' : '0', 8)];
            }
        }

        return $this->build($lines, $f, $counted);
    }

    /** @param list<array> $lines the past races as in the file of the app */
    private function build(array $lines, array $f = [], array $counted = []): array
    {
        $lines = [[...array_keys(self::RACE), 'q1', 'q3', 'q6', 't6', 't12', 't24', 't60', 'top3', 'hits'], ...$lines];
        file_put_contents($this->file, implode("\r\n", array_map(static fn ($line) => implode(',', $line), $lines)) . "\r\n"); // as Git writes it on Windows

        return TicketPatterns::build($counted, $f + self::CHOICES, $this->file);
    }

    /** A saved race and its score, as TicketStats::build() gives them for a bar of 70%; 1.5, 3, 8 and 21 are the shortest prices. */
    private static function saved(array $row = [], array $tickets = [], bool $hit = true, float $chance = .5): array
    {
        $did = ['strong' => $chance >= .7, 'chance' => $chance, 'bets' => 3, 'hit' => $hit, 'back' => null];

        return [
            $row + ['discipline' => 'G', 'field' => '6', 'meeting' => 'Harlow ', 'race_title' => 'R11 Cup', 'race_start' => '2026-12-29 09:30:00',
                'odds' => '{"4":1.5,"1":3,"2":8,"6":21,"3":31,"5":51}', 'tickets' => json_encode($tickets + ['bankers' => [['number' => 4, 'chance' => .9]]])],
            array_fill_keys(array_keys(TicketStats::TICKETS), $did) + ['top3' => $did + ['finish' => '1302']],
        ];
    }

    /** A fact's groups: label => [past races, past hits, saved races, saved hits]. */
    private static function byFact(array $patterns, string $fact, string $ticket = 'q3'): ?array
    {
        foreach ($patterns['tickets'][$ticket]['facts'] as $f) {
            if ($f['fact'] === $fact) {
                return array_combine(array_column($f['groups'], 'label'), array_map(static fn ($g) => [$g['past']['races'], $g['past']['hits'], $g['saved']['races'], $g['saved']['hits']], $f['groups']));
            }
        }

        return null;
    }

    public function testRacesAreCountedByWhatIsKnownBeforeTheStart(): void
    {
        $patterns = $this->patterns([
            [40, .6, 30, ['runners' => 6, 'favourite' => 1.59, 'hour' => 9, 'number' => 11, 'bankers' => 1]],
            [50, .3, 10, ['runners' => 7, 'favourite' => 1.6, 'hour' => 3, 'number' => 4, 'track' => 'Pau', 'type' => 'H', 'country' => 'FR']],
        ], [], [self::saved(), self::saved(['meeting' => 'Pau', 'discipline' => 'H', 'race_title' => 'No number', 'field' => '7'], [], false)]);

        $this->assertSame(['past' => 90, 'saved' => 2], $patterns['races']);
        $this->assertSame(['5 or 6' => [40, 30, 1, 1], '7 or 8' => [50, 10, 1, 0]], self::byFact($patterns, 'runners'));
        $this->assertSame(['under $1.60' => [40, 30, 2, 1], '$1.60 to $1.99' => [50, 10, 0, 0]], self::byFact($patterns, 'favourite')); // up to the limit, not including it
        $this->assertSame(['no banker' => [50, 10, 0, 0], 'one banker' => [40, 30, 2, 1]], self::byFact($patterns, 'bankers'));
        $this->assertSame(['4 to 6' => [50, 10, 0, 0], '10 or later' => [40, 30, 1, 1]], self::byFact($patterns, 'number')); // one saved race has no number
        $this->assertSame(['00:00 to 04:00 UTC' => [50, 10, 0, 0], '08:00 to 12:00 UTC' => [40, 30, 2, 1]], self::byFact($patterns, 'hour'));
        $this->assertSame(['Harness' => [50, 10, 1, 0], 'Greyhound' => [40, 30, 1, 1]], self::byFact($patterns, 'type')); // names: the most races first
        $this->assertSame(['30 to 40%' => [50, 10, 0, 0], '60 to 70%' => [40, 30, 0, 0]], self::byFact($patterns, 'chance')); // the saved ones, at 50%, are too few to be shown
        $this->assertNull(self::byFact($patterns, 'fourth')); // $9 for all past races: no difference to show
    }

    public function testTheCountryIsTheOneSavedWithTheTicketOrElseThatOfTheTrack(): void
    {
        $past     = [[40, .5, 20, []], [50, .5, 20, ['track' => 'Pau', 'country' => 'FR']], [60, .5, 20, ['country' => 'XY', 'track' => 'New']]];
        $patterns = $this->patterns($past, [], [self::saved(), self::saved([], ['country' => 'FR']), self::saved(['meeting' => 'Pau'], ['country' => '']), self::saved(['meeting' => 'Nowhere'])]);

        $this->assertSame(['XY' => [60, 20, 0, 0], 'France' => [50, 20, 2, 2], 'UK' => [40, 20, 1, 1]], self::byFact($patterns, 'country')); // a code without a name stays as it is; the last race has none
    }

    public function testOnlyTheRacesOfTheChoicesCount(): void
    {
        $past = [[40, .7, 30, []], [50, .6999, 10, ['bankers' => 1]], [60, .8, 50, ['type' => 'T']]];
        $all  = static fn (array $patterns) => array_map(static fn ($t) => $t['all']['past']['races'] . '+' . $t['all']['saved']['races'], $patterns['tickets']);
        $mine = [self::saved([], [], true, .75), self::saved()];

        $this->assertSame(['q3' => '150+2', 't24' => '150+2', 'top3' => '150+2'], $all($this->patterns($past, [], $mine)));
        $this->assertSame(['q3' => '90+2', 't24' => '90+2', 'top3' => '90+2'], $all($this->patterns($past, ['discipline' => 'G'], $mine))); // the saved ones come chosen by type already
        $this->assertSame(['q3' => '100+1', 't24' => '100+1', 'top3' => '150+1'], $all($this->patterns($past, ['races' => 'strong'], $mine))); // the first 3 by their own bar
        $this->assertSame(['q1', 'q3', 'q6', 't6', 't12', 't24', 't60', 'top3'], array_keys($this->patterns($past, ['quinella' => 'all', 'trifecta' => 'all'])['tickets']));

        $past = [[40, .35, 10, []], [50, .28, 10, ['bankers' => 1]], [60, .19, 10, []]]; // a banker makes no difference
        $this->assertSame(['q3' => '0+0', 't24' => '0+0', 'top3' => '40+0'], $all($this->patterns($past, ['races' => 'strong'])));
        $this->assertSame(['past' => 90, 'saved' => 0], $this->patterns($past, ['races' => 'strong', 'first3' => 20])['races']); // with any of the three
    }

    public function testAPastTicketGrowsUntilItReachesTheBar(): void
    {
        // Chances of 1, 3 and 6 pairs, of up to 6, 12, 24 and 60 bets, and of the first 3; and which of them hit
        $race  = static fn (int $q3, int $q6, int $t24, int $t60, string $hits) => [...array_values(self::RACE), 3000, $q3, $q6, 2000, 4000, $t24, $t60, 1000, $hits];
        $lines = [...array_fill(0, 30, $race(7200, 8800, 7100, 9000, '01000100')), ...array_fill(0, 30, $race(6000, 7000, 6999, 7600, '00100010')), ...array_fill(0, 30, $race(3000, 5000, 4000, 6500, '00000010'))];
        $did   = fn (array $f) => array_map(static fn ($t) => [$t['all']['past']['hits'], $t['all']['past']['races'], round($t['all']['past']['expected'], 1)], array_slice($this->build($lines, $f + ['quinella' => 'qgrow', 'trifecta' => 'tgrow'])['tickets'], 0, 2));

        $this->assertSame(['qgrow' => [60, 60, 42.6], 'tgrow' => [60, 60, 44.1]], $did(['races' => 'strong']));               // 3 pairs and 24 bets, then 6 pairs and 60 bets
        $this->assertSame(['qgrow' => [60, 90, 57.6], 'tgrow' => [90, 90, 63.6]], $did([]));                                 // in all races: the biggest where none gets there
        $this->assertSame(['qgrow' => [0, 30, 26.4], 'tgrow' => [0, 30, 27.0]], $did(['races' => 'strong', 'bar' => 80])); // grown past the size that hit
    }

    public function testTheKindsOfRaceWhereATicketHitsMostAndLeast(): void
    {
        $races = static fn (int $n, float $chance, int $runners, float $favourite, array $more = []) => [$n, $chance, (int) round($n * $chance), ['runners' => $runners, 'favourite' => $favourite] + $more];
        $t     = $this->patterns([
            $races(120, .75, 5, 1.5), $races(120, .50, 5, 2.5), $races(120, .60, 8, 1.5), $races(120, .45, 8, 2.5), $races(120, .25, 8, 4.5), $races(120, .15, 12, 4.5), $races(120, .30, 12, 2.5),
        ])['tickets']['q3'];
        $list = static fn (string $side) => array_map(static fn ($x) => implode(' + ', $x['label']) . ' ' . $x['past']['hits'] . '/' . $x['past']['races'], $t[$side]['list']);

        // 43% in all. Two facts that say the same as one of them, like greyhounds + 5 or 6 runners here, are no kind of race
        $this->assertSame(['5 or 6 runners + Favourite under $1.60 90/120', '7 or 8 runners + Favourite under $1.60 72/120', '5 or 6 runners + Favourite $2 to $2.99 60/120'], $list('most'));
        $this->assertSame(['12 or more runners + Favourite $4 or more 18/120', '7 or 8 runners + Favourite $4 or more 30/120', '12 or more runners + Favourite $2 to $2.99 36/120'], $list('least'));
        $this->assertSame([222, 360, 84, 360], [$t['most']['any']['past']['hits'], $t['most']['any']['past']['races'], $t['least']['any']['past']['hits'], $t['least']['any']['past']['races']]);

        // The favourite and the runners decide; everything else is the same for all
        $this->assertSame(['chance', 'favourite', 'runners'], array_column($t['facts'], 'fact'));
        $this->assertGreaterThan($t['facts'][2]['decides'], $t['facts'][1]['decides']);
    }

    public function testAKindOfRaceThatSaysLittleNewIsLeftOut(): void
    {
        // Nearly all races with two bankers are the ones with 5 runners and a short favourite
        $most = $this->patterns([
            [110, .8, 88, ['runners' => 5, 'favourite' => 1.5, 'bankers' => 2]], [20, .9, 18, ['runners' => 5, 'favourite' => 1.5]], [25, .3, 8, ['runners' => 12, 'favourite' => 3.5, 'bankers' => 2]],
            [120, .4, 48, ['runners' => 5]], [120, .4, 48, ['favourite' => 1.5]], [300, .3, 90, []],
        ])['tickets']['q3']['most']['list'];

        $this->assertSame([['5 or 6 runners', 'Favourite under $1.60']], array_column($most, 'label'));
    }

    public function testAFewLuckyRacesDoNotMakeAPattern(): void
    {
        $track = static fn (int $races, int $hits, float $said) => ['past' => ['races' => $races, 'hits' => $hits, 'expected' => $races * $said], 'saved' => ['races' => 0, 'hits' => 0, 'expected' => 0.0]];
        $this->assertEqualsWithDelta(.646, TicketPatterns::expect($track(41, 33, .63)), .001);     // 80% hit, but little more is to be expected than the odds said
        $this->assertEqualsWithDelta(.775, TicketPatterns::expect($track(4100, 3300, .53)), .006); // with thousands of races the hits count

        $tracks = $this->patterns([[45, .45, 36, ['track' => 'Lucky']], [45, .70, 31, ['track' => 'Clear']], [39, .9, 39, ['track' => 'Too few']], [400, .45, 180, []]])['tickets']['q3']['tracksMost']['list'];
        $this->assertSame([['Clear', 'Greyhound']], array_column($tracks, 'label'));
    }

    public function testHowTheRacesFinishByOurChoices(): void
    {
        $finishes = ['123', '1302', '0000123', '113', '122', '1233']; // the last three: dead heats for first, second and third
        $finish   = $this->patterns(array_map(static fn ($f) => [1, .5, 0, ['finish' => $f]], $finishes), [], [self::saved()])['finish'];
        $past     = $finish['past'];

        $this->assertSame(6, $past['races']);
        $this->assertSame([[1 => 5, 2 => 0, 3 => 0, 'in' => 5], [1 => 1, 2 => 3, 3 => 1, 'in' => 5], [1 => 0, 2 => 1, 3 => 3, 'in' => 4], [1 => 0, 2 => 1, 3 => 1, 'in' => 2], [1 => 1, 2 => 0, 3 => 0, 'in' => 1], [1 => 0, 2 => 1, 3 => 1, 'in' => 1]], array_values($past['places']));
        $this->assertEquals(['1-2' => 4, '1-3' => 1, '1-4' => 1, '5-6' => 1], $past['quinellas']);
        $this->assertEquals(['1-2-3' => 4, '1-2-4' => 2, '5-6-7' => 1], $past['trifectas']);
        $this->assertSame(['1-2', '1-2-3'], [array_key_first($past['quinellas']), array_key_first($past['trifectas'])]); // most often first
        $this->assertSame([3 => 4, 2 => 1, 1 => 0, 0 => 1], $past['ours']);
        $this->assertSame([[1 => 0, 2 => 0, 3 => 1], [4 => 1, 5 => 0, 6 => 0]], [$past['failed'], $past['instead']]);

        $this->assertSame([1, ['1-4' => 1], ['1-2-4' => 1]], [$finish['saved']['races'], $finish['saved']['quinellas'], $finish['saved']['trifectas']]);
    }

    public function testAResultWithoutAPlaceIsNoProblem(): void
    {
        $finish = $this->patterns([[1, .5, 0, ['finish' => '12']], [1, .5, 0, ['finish' => '023']], [1, .5, 0, ['finish' => '']]])['finish']['past'];

        $this->assertSame([3, ['1-2' => 1], []], [$finish['races'], $finish['quinellas'], $finish['trifectas']]);
        $this->assertSame([0, 0], [array_sum($finish['instead']), array_sum($finish['failed'])]);
    }

    /** The file of the app gives the figures that the page and the dashboard name as the past test. */
    public function testThePastRacesAreThoseOfThePastTest(): void
    {
        foreach (array_map(null, [...ExoticChances::BARS, 'all'], [...ExoticChances::TOP3_BARS, 'all']) as [$bar, $first3]) {
            $choices = ['races' => $bar === 'all' ? 'all' : 'strong', 'bar' => $bar === 'all' ? ExoticChances::BAR : $bar, 'first3' => (int) $first3] + self::CHOICES;
            $tickets = TicketPatterns::build([], ['quinella' => 'all', 'trifecta' => 'all'] + $choices)['tickets'];
            $grown   = TicketPatterns::build([], ['quinella' => 'qgrow', 'trifecta' => 'tgrow'] + $choices)['tickets'];
            $past    = array_map(static fn ($t) => $t['past'][$bar], TicketStats::TICKETS) + ['top3' => TicketStats::TOP3_PAST[$first3]];

            foreach ($past as $key => [$hits, $races]) {
                $all = ($tickets + $grown)[$key]['all']['past'];
                $this->assertSame([$hits, $races], [$all['hits'], $all['races']], "{$key} from {$bar}");
            }
        }

        // And what it finds there: the best kinds of race above the average, the worst below, no fact in more than two of a list
        foreach ($tickets as $key => $t) {
            $rate = static fn (array $total) => $total['hits'] / $total['races'];
            foreach (['most' => 1, 'least' => -1, 'tracksMost' => 1, 'tracksLeast' => -1] as $side => $sign) {
                $this->assertCount(5, $t[$side]['list'], "{$key} {$side}");
                $this->assertGreaterThan(0, $sign * ($rate($t[$side]['any']['past']) - $rate($t['all']['past'])), "{$key} {$side}");
                if (! str_starts_with($side, 'tracks')) {
                    $this->assertLessThanOrEqual(2, max(array_count_values(array_merge(...array_column($t[$side]['list'], 'label')))));
                }
            }
            $this->assertContains(end($t['facts'])['fact'], ['number', 'hour'], $key); // the race number and the time of day decide least
        }
    }
}
