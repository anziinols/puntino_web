<?php

use App\Libraries\AiFeatureService;
use App\Libraries\OpenRouterService;
use App\Libraries\OwnViewService;
use App\Libraries\RacingFeeds;
use App\Models\OwnViewModel;
use App\Models\RaceAnalysisModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * "AI's own view" test feature. Fake AI, feed and models: never the live ones.
 *
 * @internal
 */
final class OwnViewServiceTest extends CIUnitTestCase
{
    private static function race(int $startsIn = 3600): array
    {
        $runner = static fn (int $n, string $name, float $odds, array $more = []) => $more + ['number' => $n, 'name' => $name, 'odds' => $odds, 'form' => '4321', 'barrier' => $n,
            'details' => ['Speed map: Leader', "Price moves: opened \$9, now \${$odds} (firmed)", 'Prize money: $12,975'], 'comment' => '', 'scratched' => false];

        return ['title' => 'R1 Test', 'meeting' => 'Randwick', 'discipline' => 'T', 'start' => gmdate('c', time() + $startsIn), 'resulted' => false,
            'info' => ['Track: Good4', 'Prize: $25,000', 'Tips: 2-1'], 'comment' => 'ALPHA (1) started at $2.30 last start. Market watch on BETA.',
            'runners' => [
                $runner(1, 'Alpha', 2.0, ['comment' => 'Won well last start. Sent out favourite that day. Drawn to lead.']),
                $runner(2, 'Beta', 3.0), $runner(3, 'Gamma', 6.0), $runner(4, 'Delta', 9.0, ['scratched' => true]),
            ]];
    }

    private function service(array $race, ?OpenRouterService $ai = null, ?OwnViewModel $views = null, ?RaceAnalysisModel $analyses = null): OwnViewService
    {
        $features = $this->createStub(AiFeatureService::class);
        $features->method('settings')->willReturn(['enabled' => true, 'prompt' => 'PROMPT', 'context' => '']);
        $features->method('contextParts')->willReturn([]);
        $feeds = $this->createStub(RacingFeeds::class);
        $feeds->method('ladbrokesRace')->willReturn(['race' => $race]);

        return new class ($ai ?? $this->createStub(OpenRouterService::class), $features, $feeds, $views ?? $this->createStub(OwnViewModel::class),
            $analyses ?? $this->createStub(RaceAnalysisModel::class)) extends OwnViewService {
            public function unavailableReason(): ?string
            {
                return null;
            }
        };
    }

    public function testTheAiIsShownNothingThatGivesTheMarketAway(): void
    {
        $context = $this->service([])->context(self::race());
        $json    = json_encode($context);

        foreach (['odds', 'market', 'Price moves', 'firmed', 'favourite', 'Tips:', '$2', 'BETA'] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, str_ireplace('"name":"Beta"', '', str_replace('$25,000', '', $json)), $leak);
        }
        $this->assertSame('Won well last start. Drawn to lead.', $context['runners'][0]['comment']);
        $this->assertSame(['Speed map: Leader', 'Prize money: $12,975'], $context['runners'][0]['details']);
        $this->assertSame(['Track: Good4', 'Prize: $25,000'], $context['conditions']);
    }

    public function testPicksComeFromTheAisOwnChances(): void
    {
        $out = OwnViewService::rate(['ratings' => [
            ['number' => 3, 'win_chance' => '60%', 'confidence' => 'HIGH', 'reason' => 'Best form', 'advantages' => ['Leads'], 'risks' => []],
            ['number' => 2, 'win_chance' => 20], ['number' => 1, 'win_chance' => 20], // level: the AI's order stands, not the price
            ['number' => 4, 'win_chance' => 50],                                       // scratched
        ]], self::race()['runners']);

        $this->assertSame(['3', '2', '1'], array_column($out['picks'], 'number'));
        $this->assertSame([3 => 60.0, 2 => 20.0, 1 => 20.0], $out['chances']);
        $this->assertSame(['high', 'Gamma', ['Leads']], [$out['picks'][0]['confidence'], $out['picks'][0]['name'], $out['picks'][0]['advantages']]);
    }

    public function testTooFewRatingsAreRefused(): void
    {
        $this->expectException(RuntimeException::class);
        OwnViewService::rate(['ratings' => [['number' => 1, 'win_chance' => 100]]], self::race()['runners']);
    }

    public function testAViewIsMadeOnceAndSavedWithTheMarket(): void
    {
        $saved = null;
        $ai    = $this->createMock(OpenRouterService::class);
        $ai->expects($this->once())->method('chatJson')->willReturn(['model' => 'fake', 'finish' => 'stop', 'content' => '', 'reasoning' => '', 'usage' => ['total_tokens' => 5, 'cost' => 0.01],
            'data' => ['summary' => 'S', 'ratings' => [['number' => 2, 'win_chance' => 50], ['number' => 1, 'win_chance' => 30], ['number' => 3, 'win_chance' => 20]]]]);
        $views = $this->createStub(OwnViewModel::class);
        $views->method('forRace')->willReturnCallback(static function () use (&$saved) { return $saved; });
        $views->method('insert')->willReturnCallback(static function ($row) use (&$saved) {
            $saved = $row + ['id' => 'V1', 'created_at' => '2026-12-23 01:00:00', 'updated_at' => null];

            return 'V1';
        });

        $service = $this->service(self::race(), $ai, $views);
        $first   = $service->make('race-1', 'U1');
        $again   = $service->make('race-1', 'U2');

        $this->assertSame([true, false], [$first['new'], $again['new']]);
        $this->assertSame(['2', '1', '3'], array_column($first['view']['picks'], 'number'));
        $this->assertSame(['1', '2'], $first['view']['marketTop']);
        $this->assertSame(['pct' => 33.3, 'odds' => 3.0], array_map('floatval', json_decode($saved['market'], true)[2]));
        $this->assertSame('["4"]', $saved['scratched']);
    }

    public function testNoViewIsMadeOnceTheRaceHasStarted(): void
    {
        $ai = $this->createMock(OpenRouterService::class);
        $ai->expects($this->never())->method('chatJson');

        $this->expectExceptionMessage('before the race starts');
        $this->service(self::race(-60), $ai)->make('race-1', null);
    }

    public function testDashboardScoresUseTheAnalysisResultUntilTheirOwnIsStored(): void
    {
        $row   = static fn (string $id, ?string $positions) => ['race_id' => $id, 'positions' => $positions, 'picks' => '[{"number":"3"},{"number":"1"},{"number":"2"}]'];
        $views = $this->getMockBuilder(OwnViewModel::class)->disableOriginalConstructor()->onlyMethods(['findAll', '__call'])->getMock();
        $views->method('__call')->willReturnSelf();
        $views->method('findAll')->willReturn([$row('a', '{"1":1,"3":2,"2":3}'), $row('b', null), $row('c', null), $row('d', '{}')]);
        $analyses = $this->getMockBuilder(RaceAnalysisModel::class)->disableOriginalConstructor()->onlyMethods(['findAll', '__call'])->getMock();
        $analyses->method('__call')->willReturnSelf();
        $analyses->method('findAll')->willReturn([['race_id' => 'b', 'outcome' => '{"status":"resulted","runners":[{"n":"2","pos":1},{"n":"1"},{"n":"3"}]}']]);

        $s = $this->service([], null, $views, $analyses)->scores(['a', 'b', 'c', 'd', 'e']);

        $this->assertSame([true, 2, true], [$s['a']['hit'], $s['a']['winnerPick'], $s['a']['exotics']['quinella']]);
        $this->assertSame([false, 3, null], [$s['b']['hit'], $s['b']['winnerPick'], $s['b']['exotics']['quinella']]); // only the winner is known yet
        $this->assertSame([null, null], [$s['c'], $s['d']]);
        $this->assertArrayNotHasKey('e', $s);
    }

    public function testComparesAllSidesOnTheSameRaces(): void
    {
        $row = static fn (string $id, array $chances, ?string $positions) => ['race_id' => $id, 'race_title' => 'R', 'meeting' => 'M', 'race_start' => '2026-12-23 01:00:00', 'model' => 'm', 'cost' => 0.01,
            'picks' => json_encode(array_map(static fn ($n) => ['number' => (string) $n, 'name' => "N{$n}"], array_keys($chances))), 'chances' => json_encode($chances),
            'market' => json_encode([1 => ['pct' => 50, 'odds' => 2.0], 2 => ['pct' => 30, 'odds' => 3.0], 3 => ['pct' => 15, 'odds' => 6.0], 4 => ['pct' => 5, 'odds' => 15.0]]),
            'positions' => $positions];
        $tips = ['1', '2', '3'];

        $r = OwnViewService::compare([
            $row('a', [3 => 60, 4 => 30, 1 => 5, 2 => 5], '{"3":1,"4":2,"1":3,"2":0}'), // only the own view hit, quinella
            $row('b', [1 => 60, 2 => 30, 3 => 5, 4 => 5], '{"1":1,"2":2,"3":3,"4":0}'), // same top 2: all hit
            $row('c', [4 => 60, 3 => 30, 1 => 5, 2 => 5], '{"2":1,"1":2,"3":3}'),       // only the tips hit; own pick 1 scratched
            $row('d', [1 => 60, 2 => 30, 3 => 5, 4 => 5], null),                        // waiting
            $row('e', [1 => 60, 2 => 30, 3 => 5, 4 => 5], '{"1":1,"2":2,"3":3}'),       // no saved analysis
            $row('f', [1 => 60, 2 => 30, 3 => 5, 4 => 5], '{}'),                        // abandoned
        ], ['a' => $tips, 'b' => $tips, 'c' => $tips, 'd' => $tips, 'f' => $tips]);

        $this->assertSame([3, 1, 1], [$r['races'], $r['waiting'], $r['noTips']]);
        $this->assertSame([2, 2, 2], [$r['sides']['own']['hits'], $r['sides']['current']['hits'], $r['sides']['market']['hits']]);
        $this->assertSame(['races' => 1, 'hits' => 1], $r['agree']);
        $this->assertSame(['races' => 2, 'own' => 1, 'current' => 1], $r['differ']);
        $this->assertSame(2, $r['sides']['own']['exotics']['quinella']);
        $this->assertSame([2, 8.0], [$r['sides']['own']['bets'], $r['sides']['own']['back']]);        // $6 + $2; the scratched pick is refunded
        $this->assertSame([3, 2.0], [$r['sides']['market']['bets'], $r['sides']['market']['back']]);
        $this->assertCount(6, $r['list']);
    }
}
