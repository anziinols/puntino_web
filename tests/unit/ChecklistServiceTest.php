<?php

use App\Libraries\AiFeatureService;
use App\Libraries\ChecklistService;
use App\Libraries\OpenRouterService;
use App\Libraries\RacingFeeds;
use App\Models\ChecklistScoreModel;
use App\Models\ChecklistVersionModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Conditional checklist experiment. Fake AI, feed and models, and a temporary settings file: never the live ones.
 *
 * @internal
 */
final class ChecklistServiceTest extends CIUnitTestCase
{
    private const ITEMS = [
        ['id' => 'CL1', 'question' => 'Won or placed last start?', 'applies_to' => 'all',
            'levels' => [['points' => 0, 'label' => 'no'], ['points' => 1, 'label' => 'placed'], ['points' => 2, 'label' => 'won']]],
        ['id' => 'CL2', 'question' => 'Won on a wet track?', 'applies_to' => 'T', 'when' => ['track' => ['soft', 'heavy']],
            'levels' => [['points' => 0, 'label' => 'no'], ['points' => 3, 'label' => 'yes']]],
        ['id' => 'CL3', 'question' => 'Firming in the market?', 'applies_to' => 'all', 'when' => ['item' => 'CL1', 'min' => 2],
            'levels' => [['points' => 0, 'label' => 'no'], ['points' => 1, 'label' => 'yes']]],
        ['id' => 'CL4', 'question' => 'Mobile start draw inside?', 'applies_to' => 'H',
            'levels' => [['points' => 0, 'label' => 'no'], ['points' => 1, 'label' => 'yes']]],
    ];

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'cl');
        file_put_contents($this->path, '{}');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    private function features(): AiFeatureService
    {
        $f = new AiFeatureService();
        $this->setPrivateProperty($f, 'settingsPath', $this->path);
        $this->setPrivateProperty($f, 'filesDir', $this->path . '-files' . DIRECTORY_SEPARATOR);

        return $f;
    }

    private function bare(): ChecklistService
    {
        return (new ReflectionClass(ChecklistService::class))->newInstanceWithoutConstructor();
    }

    public function testStrictValidationNamesTheProblem(): void
    {
        $s = $this->bare();
        $this->assertCount(4, $s->normalise(self::ITEMS, true));

        $cases = [
            'the id must be CL1'  => [['id' => 'X1'] + self::ITEMS[0]],
            'listed earlier'      => [self::ITEMS[2], self::ITEMS[0]],                                                   // depends on a later item
            'no item condition'   => [self::ITEMS[0], self::ITEMS[2], ['id' => 'CL5', 'when' => ['item' => 'CL3', 'min' => 1]] + self::ITEMS[0]], // chain
            'unknown distance'    => [['when' => ['distance' => ['marathon']]] + self::ITEMS[1]],
            'give 2 to 6 levels'  => [['levels' => [['points' => 0, 'label' => 'only one']]] + self::ITEMS[0]],
            '"min" must be from 1' => [self::ITEMS[0], ['when' => ['item' => 'CL1', 'min' => 5]] + self::ITEMS[2]],
            'unknown condition'   => [['when' => ['weather' => ['fine']]] + self::ITEMS[0]],
        ];
        foreach ($cases as $expected => $items) {
            try {
                $s->normalise($items, true);
                $this->fail("No error for: {$expected}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function testLenientValidationRepairsWhatItCan(): void
    {
        $items = $this->bare()->normalise([
            ['question' => 'No id given', 'levels' => self::ITEMS[0]['levels']],
            ['id' => 'cl7', 'question' => 'Bad surface', 'applies_to' => 'T', 'when' => ['surface' => ['sand', 'dirt']], 'levels' => self::ITEMS[1]['levels']],
            ['id' => 'CL8', 'question' => '', 'levels' => self::ITEMS[0]['levels']], // dropped
        ], false);

        $this->assertSame(['CL1', 'CL7'], array_column($items, 'id'));
        $this->assertSame(['surface' => ['dirt']], $items[1]['when']);
    }

    public function testConditionsAreCheckedOnTheRaceFacts(): void
    {
        $facts = ChecklistService::facts(['discipline' => 'T', 'distance' => 1200, 'info' => ['Track: Heavy8', 'Surface: turf']]);
        $this->assertSame(['discipline' => 'T', 'track' => 'heavy', 'distance' => 'sprint', 'surface' => 'turf', 'start' => ''], $facts);

        $this->assertNull(ChecklistService::skipReason(self::ITEMS[1], $facts));
        $this->assertSame('track is good', ChecklistService::skipReason(self::ITEMS[1], ['track' => 'good'] + $facts));
        $this->assertSame("the race's track is not known", ChecklistService::skipReason(self::ITEMS[1], ['track' => ''] + $facts));
        $this->assertSame('Harness races only', ChecklistService::skipReason(self::ITEMS[3], $facts));
        $this->assertSame('if CL1 scored 2+', ChecklistService::describe(self::ITEMS[2]));

        // A venue with two surfaces leaves the surface unknown
        $this->assertSame('', ChecklistService::facts(['discipline' => 'T', 'info' => ['Surface: dirt or turf (the venue has both)']])['surface']);
    }

    public function testTotalsCountDependentItemsOnlyForQualifiedRunners(): void
    {
        $applied = [self::ITEMS[0], self::ITEMS[1], self::ITEMS[2]];
        $scores  = [
            ['item' => 'CL1', 'runner' => '1', 'points' => 2], ['item' => 'CL2', 'runner' => '1', 'points' => 3], ['item' => 'CL3', 'runner' => '1', 'points' => 1],
            ['item' => 'CL1', 'runner' => '2', 'points' => 1], ['item' => 'CL2', 'runner' => '2', 'points' => 3],
            ['item' => 'CL1', 'runner' => '3', 'points' => 0], ['item' => 'CL2', 'runner' => '3', 'points' => 0],
        ];

        $this->assertSame([
            '1' => ['points' => 6, 'max' => 6, 'rank' => 1],
            '2' => ['points' => 4, 'max' => 5, 'rank' => 2], // did not reach CL1 2+, so CL3 is not in its maximum
            '3' => ['points' => 0, 'max' => 5, 'rank' => 3],
        ], ChecklistService::totals($applied, $scores, ['1', '2', '3']));
    }

    public function testScoringRunsTwoPassesAndKeepsOnlyValidAnswers(): void
    {
        $race = ['race' => ['discipline' => 'T', 'title' => 'R1 Test', 'meeting' => 'Randwick', 'distance' => 1200, 'start' => gmdate('c', time() + 3600),
            'info' => ['Track: Heavy8'], 'runners' => [
                ['number' => 1, 'name' => 'Alpha', 'odds' => 2.0], ['number' => 2, 'name' => 'Bravo', 'odds' => 3.0],
                ['number' => 3, 'name' => 'Charlie', 'odds' => 6.0, 'scratched' => true],
            ]]];
        $feeds = $this->createStub(RacingFeeds::class);
        $feeds->method('ladbrokesRace')->willReturn($race);

        $asked   = [];
        $answers = [
            ['scores' => [
                ['item' => 'CL1', 'runner' => '1', 'points' => 2, 'reason' => 'won last start'],
                ['item' => 'CL1', 'runner' => '2', 'points' => 1],
                ['item' => 'CL2', 'runner' => '1', 'points' => 2],   // not a level of CL2: dropped
                ['item' => 'CL2', 'runner' => '2', 'points' => 3],
                ['item' => 'CL1', 'runner' => '3', 'points' => 2],   // scratched: dropped
                ['item' => 'CL1', 'runner' => '1', 'points' => 0],   // repeat: first answer kept
            ]],
            ['scores' => [['item' => 'CL3', 'runner' => '1', 'points' => 1], ['item' => 'CL3', 'runner' => '2', 'points' => 1]]], // #2 did not qualify
        ];
        $ai = $this->createStub(OpenRouterService::class);
        $ai->method('chat')->willReturnCallback(function ($feature, $messages) use (&$asked, &$answers) {
            $asked[] = $messages[1]['content'][1]['text'];

            return ['content' => json_encode(array_shift($answers)), 'finish' => 'stop', 'reasoning' => '', 'model' => 'fake', 'usage' => ['total_tokens' => 10, 'cost' => 0.01]];
        });

        $versions = $this->createStub(ChecklistVersionModel::class);
        $versions->method('current')->willReturn(['id' => 'V1', 'items' => json_encode(self::ITEMS), 'created_at' => '2026-12-22 00:00:00']);

        $saved  = null;
        $scores = $this->createMock(ChecklistScoreModel::class);
        $scores->method('findOne')->willReturn(null);
        $scores->expects($this->once())->method('insert')->willReturnCallback(static function ($row) use (&$saved) {
            $saved = $row + ['id' => 'S1', 'created_at' => '2026-12-22 01:00:00', 'updated_at' => null];

            return 'S1';
        });
        $scores->method('forRace')->willReturnCallback(static function () use (&$saved) { return $saved; });

        $service = new class ($ai, $this->features(), $versions, $scores, $feeds) extends ChecklistService {
            public function unavailableReason(): ?string
            {
                return null;
            }
        };
        $out = $service->score('race-1', null);

        $this->assertCount(2, $asked, 'base items, then the dependent item');
        $this->assertStringNotContainsString('CL4', $asked[0]);                         // harness item: not for this race
        $this->assertStringContainsString('"score_runners": [' . "\n" . '            "1"' . "\n" . '        ]', $asked[1]); // only #1 qualified for CL3
        $this->assertSame(['CL1', 'CL2', 'CL3'], array_column($out['items'], 'id'));
        $this->assertSame([['id' => 'CL4'] + self::ITEMS[3] + ['condition' => '', 'skip' => 'Harness races only']], $out['skipped']);
        $this->assertSame(['points' => 3, 'max' => 6, 'rank' => 2], $out['totals']['1']); // CL1 2 + CL2 not scored (0) + CL3 1
        $this->assertSame(['points' => 4, 'max' => 5, 'rank' => 1], $out['totals']['2']); // CL1 1 + CL2 3; CL3 not in its maximum
        $this->assertArrayNotHasKey('3', $out['totals']);
        $this->assertSame(20, $out['tokens']);
        $this->assertNull(json_decode($saved['positions'] ?? 'null'));
    }

    public function testMeasureComparesLevelsWithWhatTheMarketExpected(): void
    {
        $versions = $this->createStub(ChecklistVersionModel::class);
        $versions->method('allItems')->willReturn([['id' => 'V1', 'items' => json_encode(self::ITEMS)]]);
        $service = new ChecklistService($this->createStub(OpenRouterService::class), $this->features(), $versions,
            $this->createStub(ChecklistScoreModel::class), $this->createStub(RacingFeeds::class));

        $row = static fn (string $winner, array $points, array $market) => [
            'version_id' => 'V1',
            'positions'  => json_encode([$winner => 1]),
            'market'     => json_encode($market),
            'scores'     => json_encode(array_map(static fn ($n, $p) => ['item' => 'CL1', 'runner' => (string) $n, 'points' => $p], array_keys($points), $points)),
            'totals'     => json_encode(array_map(static fn ($p) => ['points' => $p, 'max' => 2, 'rank' => 1], $points)),
        ];

        $m = $service->measure([
            $row('1', [1 => 2, 2 => 0], [1 => 40.0, 2 => 60.0]), // top scorer won, favourite lost
            $row('2', [1 => 2, 2 => 0], [1 => 50.0, 2 => 50.0]), // joint favourites: #2 counts as a favourite win
        ]);

        $this->assertSame(2, $m['races']);
        $this->assertSame([50, 1, 50, 1], [$m['top_won_pct'], $m['top_won'], $m['favourite_pct'], $m['favourite_won']]);
        $this->assertSame('Won or placed last start?', $m['items'][0]['question']);
        $this->assertSame(['runners' => 2, 'wins' => 1, 'expected' => 0.9, 'priced' => 2], $m['items'][0]['levels'][2]);
        $this->assertSame(['runners' => 2, 'wins' => 1, 'expected' => 1.1, 'priced' => 2], $m['items'][0]['levels'][0]);
    }
}
