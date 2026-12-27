<?php

use App\Libraries\AnalysisStats;
use App\Libraries\ChatTools;
use App\Libraries\PastCases;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class PastCasesTest extends CIUnitTestCase
{
    private const NOW = ['band' => 'middle (351-450m)', 'meeting' => 'ballarat', 'track' => 'good', 'start' => '', 'class' => 'grade 5', 'size' => 8];

    private static function row(array $over = [], array $race = []): array
    {
        return $over + [
            'race_id' => 'R1', 'race_date' => '2026-12-15', 'meeting' => 'Ballarat', 'race_title' => 'Race 4',
            'distance_band' => 'middle (351-450m)', 'track' => 'good', 'race_class' => 'grade 5', 'field_size' => 8,
            'profile' => json_encode(['race' => $race + ['distance_m' => 390, 'track' => 'good', 'field_size' => 8, 'pace' => 'hot'],
                'winner' => ['number' => '7', 'name' => 'Fast Dog', 'odds' => 6.5, 'type_label' => 'Fancied · on-pace · in form', 'barrier' => 7]]),
            'analysis' => json_encode(['picks' => [['number' => '1', 'name' => 'Inside Dog'], ['number' => '7', 'name' => 'Fast Dog'], ['number' => '3', 'name' => 'Third']],
                'roughie' => ['number' => '5']]),
            'review' => json_encode(['positions' => ['1' => 4, '7' => 1, '3' => 2, '5' => 0], 'winner' => ['number' => '7', 'name' => 'Fast Dog', 'odds' => 6.5],
                'went_wrong' => 'Rated the inside box too highly.', 'lessons' => ['Wide boxes with early speed suit 390m at Ballarat.', 'Respect firmers.']]),
        ];
    }

    public function testSimilarityNeedsTheSameBandOrCourse(): void
    {
        [$score, $why] = PastCases::similarity(self::NOW, self::row());
        $this->assertSame(4 + 3 + 2 + 1 + 1, $score); // band, course, track, class, field size (no start given)
        $this->assertSame(['same distance band', 'same course', 'same track rating', 'same class', 'similar field size'], $why);

        // another course and another band: not a case at all, however alike otherwise
        [$score] = PastCases::similarity(self::NOW, self::row(['meeting' => 'Sale', 'distance_band' => 'short (to 350m)']));
        $this->assertSame(0, $score);

        // the same course at another distance still counts, below a same-band race
        [$course] = PastCases::similarity(self::NOW, self::row(['distance_band' => 'short (to 350m)']));
        [$band]   = PastCases::similarity(self::NOW, self::row(['meeting' => 'Sale']));
        $this->assertGreaterThan(0, $course);
        $this->assertGreaterThan($course, $band);
    }

    public function testNoteSaysWhatWasTippedHowItWentAndTheLessons(): void
    {
        $note = PastCases::note(2, self::row(), ['same distance band']);

        $this->assertStringContainsString('Case C2: 2026-12-15 Ballarat – Race 4 (390m, good, 8 runners, hot pace). Match: same distance band.', $note);
        $this->assertStringContainsString('pick 1 #1 Inside Dog → 4th; pick 2 #7 Fast Dog → won; pick 3 #3 Third → 2nd; roughie #5 → unplaced.', $note);
        $this->assertStringContainsString('HIT: Pick 2 won (the winner must be one of the top 2 picks).', $note);
        $this->assertStringContainsString('Winner: #7 Fast Dog ($6.5), Fancied · on-pace · in form, barrier 7.', $note);
        $this->assertStringContainsString('What went wrong: Rated the inside box too highly.', $note);
        $this->assertStringContainsString('Lessons: Wide boxes with early speed suit 390m at Ballarat. Respect firmers.', $note);
    }

    public function testLongReviewTextIsCut(): void
    {
        $row  = self::row(['review' => json_encode(['lessons' => str_repeat('word ', 200)])]);
        $line = array_values(array_filter(explode("\n", PastCases::note(1, $row)), static fn ($l) => str_starts_with($l, 'Lessons: ')))[0];

        $this->assertLessThanOrEqual(270, mb_strlen($line));
        $this->assertStringEndsWith('…', $line);
    }

    public function testMarketPicksUseTheOddsTheAiSaw(): void
    {
        $pre   = ['runners' => [['n' => '1', 'odd' => 3.0], ['n' => '2', 'odd' => 2.2], ['n' => '3', 'odd' => 2.2], ['n' => '4', 'odd' => 9.0]]];
        $field = ['1' => ['odd' => 1.5], '2' => ['odd' => 5.0], '3' => ['odd' => 4.0], '4' => ['odd' => 10.0]];

        $m = AnalysisStats::marketPicks($pre, $field, 3);
        $this->assertSame(['2', '3', '1'], $m['picks']);       // joint favourites by number, then the next price
        $this->assertSame(['2', '3'], $m['favourites']);
        $this->assertTrue($m['preRace']);

        // no snapshot: the final odds, scratched runners left out
        $field['1']['scr'] = true;
        $m = AnalysisStats::marketPicks([], $field, 2);
        $this->assertSame(['3', '2'], $m['picks']);
        $this->assertFalse($m['preRace']);

        $this->assertNull(AnalysisStats::marketPicks([], [], 3));
        $this->assertNull(AnalysisStats::marketPicks($pre, $field, 0));
    }

    public function testARunnerAlreadyScratchedIsNotAMarketPick(): void
    {
        // The feed keeps a scratched runner's last price, so the snapshot has it too, but the AI could not pick it
        $pre = ['runners' => [['n' => '1', 'odd' => 1.8, 'scr' => 1], ['n' => '2', 'odd' => 3.0], ['n' => '3', 'odd' => 4.0], ['n' => '4', 'odd' => 9.0]]];

        $m = AnalysisStats::marketPicks($pre, [], 3);
        $this->assertSame(['2', '3', '4'], $m['picks']);
        $this->assertSame(['2'], $m['favourites']);
        $this->assertTrue($m['preRace']);

        // The market gets the quinella and the favourite's bet it would really have had
        $market = (new AnalysisStats())->build([[
            'id' => 'A', 'race_date' => '2026-12-20', 'race_title' => 'R1', 'meeting' => 'M', 'discipline' => 'G', 'model' => 'm', 'source' => 'ladbrokes', 'case_ids' => null,
            'analysis' => json_encode(['picks' => [['number' => '4'], ['number' => '2'], ['number' => '3']]]),
            'pre_race' => json_encode($pre),
            'outcome'  => json_encode(['status' => 'resulted', 'runners' => [['n' => '1', 'scr' => 1], ['n' => '2', 'pos' => 1], ['n' => '3', 'pos' => 2], ['n' => '4', 'pos' => 3]]]),
        ]])['market'];
        $this->assertSame([1, 1, 1], [$market['hits'], $market['mktExotics']['quinella'], $market['mktExotics']['trifecta']]);
        $this->assertSame(['bets' => 1, 'back' => 3.0], $market['bets']['fav']);
    }

    public function testAnalysisPageComparesTheAiWithTheMarketAndCasesAreCountedApart(): void
    {
        $outcome = static fn (array $pos) => json_encode(['status' => 'resulted', 'runners' => array_map(
            static fn ($n, $p) => ['n' => (string) $n, 'nm' => "R{$n}", 'odd' => (float) $n + 1, 'pos' => $p], array_keys($pos), $pos)]);
        $row = static fn (array $picks, array $pos, ?string $cases) => [
            'id' => 'X', 'source' => 'ladbrokes', 'race_date' => '2026-12-17', 'race_title' => 'R', 'meeting' => 'M', 'discipline' => 'G',
            'model' => 'm', 'case_ids' => $cases, 'pre_race' => null, 'outcome' => $outcome($pos),
            'analysis' => json_encode(['picks' => array_map(static fn ($n) => ['number' => (string) $n], $picks)]),
        ];

        // odds rise with the runner number, so the market's picks are always 1, 2, 3
        $stats = (new AnalysisStats())->build([
            $row([4, 5, 1], [1 => 2, 2 => 5, 3 => 6, 4 => 1, 5 => 3], '["A"]'), // AI hit, pick 1 won; market (1,2,3) did not have the winner in its top 2: miss
            $row([3, 4, 5], [1 => 1, 2 => 2, 3 => 4, 4 => 5, 5 => 6], null),    // AI miss; market hit, favourite won
        ]);

        $this->assertSame(['races' => 2, 'hits' => 1, 'favWon' => 1, 'aiHits' => 1, 'aiTopWon' => 1, 'preRace' => 0], array_slice($stats['market'], 0, 6));
        $this->assertSame([2, 1, 1], [$stats['market']['differ'], $stats['market']['aiOnly'], $stats['market']['mktOnly']]);
        $this->assertSame([0, 1], [$stats['market']['aiExotics']['quinella'], $stats['market']['mktExotics']['quinella']]);
        $this->assertSame(0, $stats['market']['bets']['ai']['bets']); // no prices from before the race: no returns
        $this->assertSame(['quinellaRaces' => 2, 'quinella' => 0, 'trifectaRaces' => 2, 'trifecta' => 0, 'trifectaBox' => 1], $stats['exotics']);

        // Guidelines and past races are reported on the Guidelines page, from the reviews
        $this->assertArrayNotHasKey('references', $stats);
        $reviewed = static fn (int $pos, ?string $cases) => ['case_ids' => $cases, 'review' => json_encode(['verdict' => $pos === 1 ? 'hit' : 'miss', 'positions' => ['4' => $pos]]),
            'analysis' => json_encode(['picks' => [['number' => '4', 'refs' => ['C1']]], 'references' => [['ref' => 'C1', 'kind' => 'case', 'text' => 'R']]])];
        $cited = AnalysisStats::citations([$reviewed(1, '["A"]'), $reviewed(5, null)]);
        $this->assertSame(['with' => ['races' => 1, 'hits' => 1, 'topWon' => 1], 'without' => ['races' => 1, 'hits' => 0, 'topWon' => 0]], $cited['learning']);
        $this->assertSame([['case', 2, 1]], array_map(static fn ($r) => [$r['kind'], $r['analyses'], $r['hits']], $cited['references']));
        $this->assertSame([2, 1], [$stats['byDiscipline']['G']['mktRaces'], $stats['byDiscipline']['G']['mktHits']]);
        $this->assertTrue(AnalysisStats::hadCases('["A"]'));
        $this->assertFalse(AnalysisStats::hadCases('[]'));
        $this->assertFalse(AnalysisStats::hadCases(null));
    }

    public function testResultsAreGroupedByTheRunnersThatStarted(): void
    {
        $row = static fn (int $started, int $scratched, array $picks) => [
            'id' => 'X', 'source' => 'ladbrokes', 'race_date' => '2026-12-17', 'race_title' => 'R', 'meeting' => 'M', 'discipline' => 'G',
            'model' => 'm', 'case_ids' => null, 'pre_race' => null,
            'outcome'  => json_encode(['status' => 'resulted', 'runners' => array_map(
                static fn ($n) => ['n' => (string) $n] + ($n <= $started ? ['pos' => $n] : ['scr' => 1]), range(1, $started + $scratched))]),
            'analysis' => json_encode(['picks' => array_map(static fn ($n) => ['number' => (string) $n], $picks)]),
        ];
        $stats = (new AnalysisStats())->build([$row(12, 0, [5, 6, 7]), $row(8, 0, [1, 2, 3]), $row(6, 2, [2, 1, 3]), $row(6, 0, [1, 3, 2]), $row(7, 0, [4, 5, 6])]);

        $this->assertSame([6, 8, PHP_INT_MAX], array_keys($stats['bySize'])); // smallest first; no 9 to 11 races
        $this->assertSame([2, 2, 1], array_column($stats['bySize'], 'races')); // the scratched two do not count
        $this->assertSame([1, 0, 2], [$stats['bySize'][6]['exotics']['quinella'], $stats['bySize'][6]['exotics']['trifecta'], $stats['bySize'][6]['exotics']['trifectaBox']]);
        $this->assertSame(1, $stats['bySize'][8]['exotics']['trifecta']);
        $this->assertSame(['6 or fewer', '7 to 8', '12 or more'], array_keys(ChatTools::statsContext($stats, [])['by_number_of_runners']));
    }

    public function testReturnsAndMovesUseThePricesTheAiSaw(): void
    {
        $runner = static fn ($n, $odd, $mkt, $adj) => ['n' => (string) $n, 'odd' => $odd, 'mkt' => $mkt, 'adj' => $adj];
        $m      = (new AnalysisStats())->build([[
            'id' => 'A', 'race_date' => '2026-12-20', 'race_title' => 'R1', 'meeting' => 'M', 'discipline' => 'T', 'model' => 'm', 'source' => 'ladbrokes', 'case_ids' => null,
            'analysis' => json_encode(['picks' => [['number' => '2', 'name' => 'B'], ['number' => '1', 'name' => 'A']], 'value' => ['number' => '4', 'name' => 'D']]),
            'pre_race' => json_encode(['runners' => [$runner(1, 2.0, 40, -2), $runner(2, 4.0, 20, 5), $runner(3, 5.0, 20, 0), $runner(4, 6.0, 20, 3)]]),
            'outcome'  => json_encode(['status' => 'resulted', 'runners' => [['n' => '1', 'pos' => 2], ['n' => '2', 'pos' => 1, 'odd' => 9.0], ['n' => '3', 'pos' => 3], ['n' => '4', 'scr' => 1]]]),
        ]])['market'];

        $this->assertSame(['bets' => 1, 'back' => 4.0], $m['bets']['ai']);    // at $4 when analysed, not the final $9
        $this->assertEquals(['bets' => 1, 'back' => 0], $m['bets']['fav']);
        $this->assertEquals(['bets' => 0, 'back' => 0], $m['bets']['value']); // scratched: refunded
        $this->assertEquals(['runners' => 1, 'won' => 1, 'expected' => 0.25], $m['up']); // 20 of the 80% still running
        $this->assertEquals(['runners' => 1, 'won' => 0, 'expected' => 0.5], $m['down']);
    }
}
