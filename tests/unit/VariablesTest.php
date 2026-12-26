<?php

use App\Libraries\RaceAnalysisService;
use App\Libraries\VariableCatalog;
use App\Libraries\VariableService;
use App\Libraries\VariableStats;
use App\Models\RaceFactModel;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class VariablesTest extends CIUnitTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = WRITEPATH . 'cache/variables-test-' . uniqid() . '.json'; // never the live settings
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /** Six greyhounds; runner 5 is in form, fast and leads, but is 5th in the market. */
    private static function race(array $extra = []): array
    {
        $run = static fn (int $n, float $odds, string $form, string $time, string $map, array $more = []) => $more + ['number' => $n, 'name' => "R{$n}", 'barrier' => $n, 'odds' => $odds,
            'form' => $form, 'age' => 2, 'sex' => 'D', 'trainer' => "T{$n}", 'details' => ["Best time: {$time}s", "Speed map: {$map}", 'Prize money: $' . (1000 * $n)]];

        return $extra + ['discipline' => 'G', 'distance' => 400, 'info' => ['Tips: 5-1-2'], 'runners' => [
            $run(1, 2.0, '6678', '23.50', 'Midfield'), $run(2, 4.0, '123', '23.40', 'Midfield'), $run(3, 6.0, '321', '23.30', 'Backmarker'),
            $run(4, 9.0, '4x5', '23.20', 'Midfield', ['sex' => 'B']), $run(5, 12.0, '3121', '22.90', 'Leader'), $run(6, 21.0, '55x', '23.60', 'On Pace')]];
    }

    public function testFindsTheVariablesOfEachRunner(): void
    {
        $has = VariableCatalog::forField(self::race());

        foreach (['form_overlooked', 'last_win_overlooked', 'time_overlooked', 'leader_overlooked', 'many_signs_overlooked', 'fastest_clear', 'lone_leader', 'feed_tip', 'wide', 'leader_wide'] as $key) {
            $this->assertContains($key, $has['5'], $key);
        }
        $this->assertContains('favourite', $has['1']);
        $this->assertContains('favourite_doubts', $has['1']); // poor form, slow, low earner
        $this->assertNotContains('form_overlooked', $has['1']);
        $this->assertContains('declining', $has['2']);
        $this->assertContains('improving', $has['3']);
        $this->assertContains('second_up', $has['4']);
        $this->assertContains('female', $has['4']);
        $this->assertContains('resuming', $has['6']);
        $this->assertSame([], array_diff(array_merge(...array_values($has)), array_keys(VariableCatalog::forType('G'))));
    }

    public function testWithoutOddsNoVariableUsesAPrice(): void
    {
        foreach (VariableCatalog::forField(RaceAnalysisService::withoutOdds(self::race())) as $keys) {
            $this->assertSame([], array_filter($keys, [VariableCatalog::class, 'needsOdds']));
        }
    }

    public function testEveryVariableIsDescribedAndCanComeUp(): void
    {
        $source = file_get_contents(APPPATH . 'Libraries/VariableCatalog.php');
        foreach (VariableCatalog::ALL as $key => $v) {
            $this->assertCount(4, $v);
            $this->assertArrayHasKey($v[0], VariableCatalog::GROUPS);
            $this->assertTrue(str_contains($source, "\$set(\$k, '{$key}'") || in_array($key, ['flag_good', 'flag_bad'], true), $key);
        }
    }

    public function testFactsNeverHoldTheResult(): void
    {
        $race = self::race(['resulted' => true, 'dividends' => ['x']]);
        $race['runners'][0] += ['position' => 1, 'note' => '2L'];
        $facts = json_encode(RaceFactModel::trim($race));

        foreach (['position', 'note', 'dividends', 'resulted'] as $leak) {
            $this->assertStringNotContainsString($leak, $facts);
        }
        $this->assertSame(VariableCatalog::forField(self::race()), VariableCatalog::forField(json_decode($facts, true)));
    }

    public function testMeasuresAgainstTheOddsAndLeavesOutLateScratchings(): void
    {
        $outcome = static fn (int $winner, ?int $scr = null) => json_encode(['status' => 'resulted', 'runners' => array_map(
            static fn ($n) => ['n' => (string) $n, 'pos' => $n === $winner ? 1 : null] + ($n === $scr ? ['scr' => 1] : []), range(1, 6))]);
        $row   = static fn (string $o) => ['race_id' => 'x', 'race_date' => '2026-12-26', 'discipline' => 'G', 'facts' => json_encode(self::race()), 'outcome' => $o];
        $stats = VariableStats::build([$row($outcome(5)), $row($outcome(1, 6)), $row(json_encode(['status' => 'resulted', 'runners' => []]))]);

        $this->assertSame(['' => 2, 'G' => 2], $stats['races']);
        $r = $stats['variables']['G']['form_overlooked']; // runner 5 twice, won once at $12
        $this->assertSame([2, 1.0, 50.0, 500.0], [$r['runners'], $r['wins'], $r['rate'], $r['return']]);
        $this->assertLessThan(10, $r['expectedRate']);
        $this->assertSame(1, $stats['variables']['G']['outsider']['runners']);
        $this->assertSame('few', $r['verdict']);
        $this->assertSame('promising', VariableStats::verdict(60, 2.4, [2, 3]));
        $this->assertSame('none', VariableStats::verdict(60, 2.4, [-1, 6]));
        $this->assertSame('proven', VariableStats::verdict(150, 3.2, [4, 5]));
    }

    public function testFairChancesTakeMoreMarginOffLongPrices(): void
    {
        $field = self::race()['runners'];
        $even  = App\Libraries\MarketOdds::chances($field);
        $fair  = App\Libraries\MarketOdds::fairChances($field);

        $this->assertEqualsWithDelta(1.0, array_sum($fair), 1e-9);
        $this->assertGreaterThan($even['1'], $fair['1']);
        $this->assertLessThan($even['6'], $fair['6']);
        $this->assertNull(App\Libraries\MarketOdds::fairChances([['number' => 1, 'odds' => 0]]));
    }

    public function testTheAiGetsOnlySwitchedOnVariablesWithTheirRecord(): void
    {
        $service = new VariableService($this->file);
        $stats   = ['variables' => ['G' => ['form_overlooked' => ['runners' => 200, 'rate' => 14.0, 'expectedRate' => 8.0, 'gap' => 6.0, 'verdict' => 'proven']]]];
        $out     = $service->forRace(self::race(), false, $stats);

        $this->assertStringContainsString('form_overlooked: 2+ wins in its last 5 starts, 4th in the market or longer. PROVEN, move up: 200 runners won 14%', $out['text']);
        $this->assertStringContainsString('fastest: The fastest best time in the field, alone or shared. Too few past races.', $out['text']);

        $service->save(true, array_diff(array_keys(VariableCatalog::ALL), ['form_overlooked']));
        $this->assertNotContains('form_overlooked', $service->forRace(self::race(), false, $stats)['runners']['5']);

        $service->save(false, array_keys(VariableCatalog::ALL));
        $this->assertSame('', $service->forRace(self::race(), false, $stats)['text']);
        $this->assertNotSame((new VariableService($this->file . 'x'))->fingerprint(), $service->fingerprint());
    }

    public function testCountsHowTheAiUsedThem(): void
    {
        $runners = ['1' => ['favourite'], '5' => ['form_overlooked', 'fastest']];
        $used    = VariableService::used(['ratings' => [['number' => 5, 'variables' => ['form_overlooked', 'made_up', 'favourite']], ['number' => 1, 'variables' => 'x'], ['number' => 9, 'variables' => ['fastest']]]], $runners);
        $this->assertSame(['5' => ['form_overlooked']], array_combine(array_map('strval', array_keys($used)), $used));

        $analysis = VariableService::apply(['picks' => [['number' => '5']]], $runners, $used);
        $this->assertSame([true, false], array_column($analysis['picks'][0]['variables'], 'used'));

        $row = ['analysis' => json_encode($analysis), 'pre_race' => json_encode(['runners' => [['n' => '5', 'mkt' => 8.0, 'adj' => 3], ['n' => '1', 'mkt' => 40.0, 'adj' => 0]]]),
            'outcome' => json_encode(['runners' => [['n' => '5', 'pos' => 1], ['n' => '1', 'pos' => 2]]])];
        $this->assertSame([['key' => 'form_overlooked', 'side' => 'up', 'runners' => 1, 'won' => 1, 'expected' => 0.08]],
            VariableService::aiUse([$row, ['analysis' => '{}'] + $row])['moves']);
    }
}
