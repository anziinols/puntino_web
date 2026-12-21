<?php

use App\Libraries\RaceProfiler;
use App\Models\RaceProfileModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class RaceProfilerTest extends CIUnitTestCase
{
    private function race(): array
    {
        $runner = static fn (int $n, int $barrier, float $odds, ?int $pos, string $form, string $style, string $move, string $prize, bool $scr = false) => [
            'number' => $n, 'name' => "Runner {$n}", 'barrier' => $barrier, 'odds' => $odds, 'position' => $pos, 'form' => $form,
            'age' => 4, 'sex' => 'G', 'weight' => (58 - $n) . 'kg', 'jockey' => "J{$n}", 'trainer' => "T{$n}", 'scratched' => $scr,
            'note' => $pos === 2 ? '0.5L' : '',
            'details' => ["Speed map: {$style}", "Price moves: opened \$5, now \${$odds} ({$move})", 'Breeding: SIRE ONE (AUS) – DAM', "Prize money: \${$prize}"],
        ];

        return [
            'discipline' => 'T', 'meeting' => 'Taree', 'title' => 'R3 Maiden Plate', 'distance' => 1200,
            'info' => ['Track: Soft 6', 'Weather: Fine'],
            'runners' => [
                $runner(1, 1, 2.5, 2, '3x21', 'Leader', 'firmed', '50,000'),
                $runner(2, 5, 4.0, 1, '5411', 'Leader', 'firmed', '80,000'),
                $runner(3, 9, 9.0, 3, '000', 'Backmarker', 'drifted', '1,000'),
                $runner(4, 3, 21, null, '', 'Midfield', 'steady', '0'),
                $runner(5, 7, 15, null, '9', 'On Pace', 'drifted', '0', true),
            ],
        ];
    }

    public function testProfilesTheRaceAndItsWinner(): void
    {
        $pre = ['runners' => [
            ['n' => '1', 'odd' => 2.4, 'prob' => 40], ['n' => '2', 'odd' => 4.2, 'prob' => 30],
            ['n' => '3', 'odd' => 8, 'prob' => 20], ['n' => '4', 'odd' => 26, 'prob' => 10],
        ]];
        $analysis = ['picks' => [['number' => '1'], ['number' => '2']], 'value' => ['number' => '3']];

        $p = RaceProfiler::profile($this->race(), $pre, $analysis);
        $r = $p['race'];
        $w = $p['winner'];

        $this->assertSame('sprint (1101-1400m)', $r['distance_band']);
        $this->assertSame('soft', $r['track']);
        $this->assertSame('maiden', $r['class']);
        $this->assertSame(4, $r['field_size']);           // the scratched runner does not count
        $this->assertSame(['#1 Runner 1'], $r['favourite']);
        $this->assertSame(2.4, $r['favourite_odds']);     // pre-race price, not the feed's
        $this->assertSame('clear favourite', $r['market']);
        $this->assertSame('genuine', $r['pace']);         // two leaders
        $this->assertSame(2, $r['favourite_finished']);
        $this->assertSame('0.5L', $r['margin']);

        $this->assertSame('2', $w['number']);
        $this->assertSame(5, $w['barrier']);
        $this->assertSame('wide', $w['barrier_place']);   // barrier 5 in a field of 4
        $this->assertSame(2, $w['market_rank']);
        $this->assertSame(4.2, $w['odds']);
        $this->assertSame('Leader', $w['run_style']);
        $this->assertSame(1, $w['last_start']);
        $this->assertSame(2, $w['wins_last5']);
        $this->assertSame(1, $w['prize_rank']);
        $this->assertSame(2, $w['ai_rank']);
        $this->assertSame('pick 2', $w['tipped_as']);
        $this->assertSame('SIRE ONE (AUS)', $w['sire']);
        $this->assertSame(['market_top3', 'firmed', 'wide', 'led', 'last_start_win', 'in_form', 'top_earner', 'ai_tipped'], $w['traits']);
        $this->assertSame('fancied|on_pace|in_form', $w['type']);
        $this->assertSame('Fancied (2nd-3rd in market) · on-pace · in form', $w['type_label']);
    }

    public function testWithoutASnapshotTheFeedOddsAreUsed(): void
    {
        $p = RaceProfiler::profile($this->race(), null, []);
        $this->assertSame(4.0, $p['winner']['odds']);
        $this->assertSame('post-race feed', $p['race']['odds_from']);
        $this->assertArrayNotHasKey('tipped_as', $p['winner']);
        $this->assertNotContains('ai_tipped', $p['winner']['traits']);
    }

    public function testHelpers(): void
    {
        $this->assertSame(['last' => 1, 'wins5' => 2, 'places5' => 4, 'starts' => 6], RaceProfiler::form('6x53211'));
        $this->assertSame(['last' => 10, 'wins5' => 0, 'places5' => 0, 'starts' => 2], RaceProfiler::form('90'));
        $this->assertSame(['last' => null, 'wins5' => 0, 'places5' => 0, 'starts' => 0], RaceProfiler::form('x'));

        $this->assertSame('inside', RaceProfiler::barrierPlace('G', 2, 8));
        $this->assertSame('wide', RaceProfiler::barrierPlace('G', 8, 6));
        $this->assertSame('middle', RaceProfiler::barrierPlace('T', 6, 12));
        $this->assertNull(RaceProfiler::barrierPlace('T', null, 12));

        $this->assertSame('short (to 350m)', RaceProfiler::distanceBand('G', 300));
        $this->assertSame('middle (1801-2300m)', RaceProfiler::distanceBand('H', 2140));
        $this->assertSame('', RaceProfiler::distanceBand('T', null));

        $this->assertSame('benchmark 58', RaceProfiler::raceClass('R5 Hcp BM58'));
        $this->assertSame('group 1', RaceProfiler::raceClass('Cox Plate Group 1'));
        $this->assertSame('grade 5', RaceProfiler::raceClass('Race 4 Grade 5'));
        $this->assertSame('', RaceProfiler::raceClass('Race 2'));

        $this->assertSame(['a' => 1, 'b' => 1, 'c' => 3], RaceProfiler::ranks(['a' => 2.0, 'b' => 2.0, 'c' => 5.0, 'd' => null], true));
    }

    public function testWinningTypes(): void
    {
        $form = static fn (string $f) => RaceProfiler::form($f);

        $this->assertSame('favourite|on_pace|in_form', RaceProfiler::winnerType(1, 2.0, 'leader', $form('x12'))['key']);
        $this->assertSame('outsider|closer|out_of_form', RaceProfiler::winnerType(7, 21, 'backmarker', $form('8765'))['key']);
        $this->assertSame('mid|midfield|in_form', RaceProfiler::winnerType(5, 9, 'midfield', $form('1x51'))['key']);
        $this->assertSame('unpriced|unknown|unraced', RaceProfiler::winnerType(null, null, null, $form(''))['key']);
        // an unknown run style is left out of the label
        $this->assertSame('Outsider ($15+) · out of form', RaceProfiler::typeLabel('outsider|unknown|out_of_form'));
    }

    public function testDescribeShowsSharesOfWinners(): void
    {
        $text = RaceProfileModel::describe([
            'races' => 10, 'traits' => ['led' => 6, 'favourite' => 4], 'market' => ['favourite' => 4, '2nd-3rd' => 5, '4th or longer' => 1],
            'barrier' => ['inside' => 5], 'style' => ['leader' => 6], 'pace' => [], 'median_odds' => 3.5,
            'types' => [['key' => 'favourite|on_pace|in_form', 'label' => 'Favourite · on-pace · in form', 'wins' => 4, 'examples' => []]],
        ], 'Greyhound, short (to 350m)');

        $this->assertStringContainsString('10 reviewed races like this one (Greyhound, short (to 350m))', $text);
        $this->assertStringContainsString('Winner in the market: favourite 40%, 2nd-3rd 50%, 4th or longer 10%.', $text);
        $this->assertStringContainsString('Median winning price: $3.5.', $text);
        $this->assertStringNotContainsString('Pace of those races', $text);
        $this->assertStringContainsString('Winning types (market standing · run style · recent form) seen more than once: Favourite · on-pace · in form 4 of 10 (40%).', $text);
        $this->assertStringContainsString('Run style (speed map): leader 100% (known for 6 of 10 races)', str_replace("Winner's run style", 'Run style', $text));
    }

    public function testDescribeComparesWinnersWithTheFieldAndHidesOneOffTypes(): void
    {
        $text = RaceProfileModel::describe([
            'races' => 10, 'traits' => [], 'market' => [], 'barrier' => [], 'style' => [], 'pace' => [], 'median_odds' => null,
            'types' => [['key' => 'fancied|midfield|in_form', 'label' => 'Fancied · midfield · in form', 'wins' => 1, 'examples' => []]],
            'field_races' => 10,
            'edges' => RaceProfileModel::edges(
                ['inside' => 5, 'drifted' => 0, 'top_earner' => 4, 'fastest' => 1],
                ['inside' => 2.5, 'drifted' => 2.6, 'top_earner' => 3.75, 'fastest' => 1.25],
            ),
        ], 'Greyhound');

        $this->assertStringContainsString('No winning type has won more than once yet', $text);
        $this->assertStringContainsString("Winners had these more often than chance:\n- Inside barrier or box: 5 winners vs 2.5 by chance (2x)", $text);
        $this->assertStringContainsString("Winners had these less often than chance:\n- Drifted in the market: 0 winners vs 2.6 by chance (0x)", $text);
        // 4 vs 3.75 is no edge; 1 winner is too few to count even at 0.8x
        $this->assertStringContainsString('About as often as chance, or too few races to tell: top-3 prize money in the field, fastest best time in the field.', $text);
        $this->assertStringNotContainsString('Tipped by the AI', $text);
    }

    public function testEveryStarterGetsAProfileAndTheFieldIsCounted(): void
    {
        $runner = static fn (int $n, float $odds, string $style, string $form, array $extra = []) => [
            'number' => $n, 'name' => "R{$n}", 'barrier' => $n, 'odds' => $odds, 'form' => $form,
            'details' => ["Speed map: {$style}"], 'position' => $extra['position'] ?? null, 'scratched' => $extra['scratched'] ?? false,
        ];
        $race = ['discipline' => 'G', 'distance' => 300, 'info' => ['Track: Good'], 'runners' => [
            $runner(1, 2.0, 'Leader', '1111', ['position' => 2]),
            $runner(2, 4.0, 'Midfield', '2341', ['position' => 1]),
            $runner(3, 9.0, 'Backmarker', '8765', ['position' => 3]),
            $runner(4, 30.0, 'Leader', '', ['scratched' => true]),
        ]];

        $runners = RaceProfiler::runners($race);
        $this->assertSame(['1', '2', '3'], array_map('strval', array_keys($runners)));   // scratched left out
        $this->assertSame('favourite|on_pace|in_form', $runners['1']['type']);
        $this->assertContains('led', $runners['1']['traits']);
        $this->assertNotContains('ai_tipped', $runners['1']['traits']);

        $p = RaceProfiler::profile($race, null, ['picks' => [['number' => '2']]]);
        $this->assertSame(3, $p['field']['runners']);
        $this->assertSame(1, $p['field']['traits']['favourite']);
        $this->assertSame(3, $p['field']['traits']['market_top3']);
        $this->assertSame(1, $p['field']['types']['fancied|midfield|in_form']);
        $this->assertContains('ai_tipped', $p['winner']['traits']);                // the winner still records the AI's view
        $this->assertSame($runners['2']['traits'], array_values(array_diff($p['winner']['traits'], RaceProfiler::AI_TRAITS)));

        // each runner against those past races: the type and traits that won clearly more or less often than chance
        $stats = ['field_races' => 10, 'edges' => [
            'led' => ['wins' => 5, 'expected' => 2.5, 'lift' => 2.0],
            'favourite' => ['wins' => 1, 'expected' => 2.5, 'lift' => 0.4],
        ], 'type_edges' => []];
        $m = RaceProfileModel::matches($runners, $stats);
        $this->assertSame('won more often than chance: leader on the speed map (2x); won less often than chance: favourite (0.4x)', $m['1']['match']);
        $this->assertStringStartsWith('Favourite · on-pace · in form; favourite, top 3 in the market', $m['1']['profile']);
        $this->assertSame('', RaceProfileModel::matches($runners, null)['2']['match']);

        // profile match score: log2 of each clear edge's lift, summed (led 2x = +1, favourite 0.4x = -1.32)
        $this->assertSame(-0.3, $m['1']['score']);
        $this->assertSame(['leader on the speed map (2x)'], $m['1']['for']);
        $this->assertSame(0.0, RaceProfileModel::matches($runners, null)['1']['score']);
        $this->assertSame(0.0, RaceProfileModel::scoreOf(['wins' => 3, 'expected' => 2.8, 'lift' => 1.07])); // about chance: no score
        $this->assertSame(2.0, RaceProfileModel::scoreOf(['wins' => 9, 'expected' => 1.0, 'lift' => 9.0]));  // capped at 4x
        $this->assertSame(-2.0, RaceProfileModel::scoreOf(['wins' => 0, 'expected' => 3.0, 'lift' => 0.0])); // capped at 1/4x

        // best match: the highest score above 0, never a scratched runner
        $scores = ['1' => ['score' => 1.5], '2' => ['score' => 0.8], '3' => ['score' => -0.4]];
        $this->assertSame('1', RaceProfileModel::bestMatch($scores));
        $this->assertSame('2', RaceProfileModel::bestMatch($scores, ['runners' => [['number' => 1, 'scratched' => true]]]));
        $this->assertNull(RaceProfileModel::bestMatch(['1' => ['score' => 0.0], '2' => ['score' => -1.0]]));
    }

    /** The labels the feed really uses, front to back: "Pace", not "On pace", and "Off Pace" ahead of midfield. */
    public function testReadsEverySpeedMapLabel(): void
    {
        $want = [
            'Leader' => ['led', 'on_pace'], 'Pace' => ['on_pace', 'on_pace'], 'Off Pace' => [null, 'on_pace'],
            'Midfield' => [null, 'midfield'], 'Off Midfield' => ['back', 'closer'], 'Backmarker' => ['back', 'closer'],
        ];
        $runners = [];
        foreach (array_keys($want) as $i => $label) {
            $runners[] = ['number' => $i + 1, 'name' => $label, 'barrier' => $i + 1, 'odds' => 5.0, 'form' => '555', 'details' => ["Speed map: {$label}"], 'position' => $i + 1];
        }
        $race = ['discipline' => 'T', 'distance' => 1200, 'info' => [], 'runners' => $runners];

        $got = RaceProfiler::runners($race);
        foreach (array_values($want) as $i => [$trait, $style]) {
            $r = $got[(string) ($i + 1)];
            $this->assertSame($trait === null ? [] : [$trait], array_values(array_intersect(['led', 'on_pace', 'back'], $r['traits'])));
            $this->assertSame($style, explode('|', $r['type'])[1]);
        }
        $this->assertSame(['Leader', 'On pace', 'Off pace', 'Midfield', 'Off midfield', 'Backmarker'], array_keys(RaceProfiler::profile($race, null, [])['race']['speed_map']));
    }
}
