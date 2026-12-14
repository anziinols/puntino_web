<?php

use App\Libraries\AiSettingsService;
use App\Libraries\TipDecisionService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class TipDecisionServiceTest extends CIUnitTestCase
{
    private function call(string $method, ...$args)
    {
        $service = (new ReflectionClass(TipDecisionService::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod($service, $method))->invoke($service, ...$args);
    }

    private function tips(): array
    {
        return $this->call('tips', [
            'picks' => [
                ['number' => '4', 'name' => 'Alpha', 'win_chance' => '30%', 'reason' => 'Good form'],
                ['number' => '7', 'name' => 'Bravo', 'win_chance' => '', 'reason' => ''],
            ],
            'value'   => ['number' => '7', 'name' => 'Bravo', 'reason' => 'Overs'],
            'roughie' => ['number' => '11', 'name' => 'Charlie', 'reason' => ''],
        ]);
    }

    public function testTipsMergeRolesPerRunnerAndCriteriaAddOther(): void
    {
        $tips = $this->tips();

        $this->assertSame(['pick 2', 'value'], $tips['7']['roles']);
        $this->assertSame(['runner_4', 'runner_7', 'runner_11', 'other'], array_keys($this->call('criteria', $tips)));
    }

    public function testLikelyHitIsHighestTipProbability(): void
    {
        $out = $this->call('clean', [
            'choice'        => 'other',
            'confidence'    => 0.41,
            'probabilities' => ['runner_4' => 0.286, 'runner_7' => 0.31, 'runner_11' => 0.05, 'runner_99' => 0.9, 'other' => 0.354],
        ], $this->tips());

        $this->assertSame('7', $out['likely']);          // "other" never wins the dot
        $this->assertSame(29, $out['probabilities'][4]);
        $this->assertArrayNotHasKey(99, $out['probabilities']);
        $this->assertSame(35, $out['other']);
        $this->assertSame(41, $out['confidence']);
    }

    private function race(array $odds, array $form = []): array
    {
        $runners = [];
        foreach ($odds as $n => $o) {
            $runners[] = ['number' => (string) $n, 'name' => "R{$n}", 'odds' => $o, 'form' => $form[$n] ?? '1234'];
        }

        return ['runners' => $runners];
    }

    private function calibrate(array $decision, array $race, float $w = 0.5, int $max = 60, int $thin = 50): array
    {
        $config                         = new \Config\Ai();
        $config->decisionModelWeight    = $w;
        $config->decisionMaxProbability = $max;
        $config->decisionThinDataCap    = $thin;

        return $this->call('calibrate', $decision, $race, $config);
    }

    public function testOverconfidentPickIsPulledTowardMarket(): void
    {
        // 4 runners at 2.50, 4.00, 5.00, 10.00: book 0.4+0.25+0.2+0.1 = 0.95 → market 42/26/21/11
        $out = $this->calibrate(
            ['likely' => '1', 'probabilities' => ['1' => 90, '2' => 6], 'other' => 4, 'confidence' => 80],
            $this->race([1 => 2.5, 2 => 4.0, 3 => 5.0, 4 => 10.0]),
            0.5, 100, 100,
        );

        $this->assertSame(66, $out['probabilities']['1']);  // (0.90 + 0.421) / 2
        $this->assertSame(16, $out['probabilities']['2']);  // (0.06 + 0.263) / 2
        $this->assertSame(18, $out['other']);               // (0.04 + 0.316) / 2
        $this->assertSame(90, $out['raw']['probabilities']['1']);
        $this->assertSame(['1' => 42, '2' => 26], $out['market']);
        $this->assertSame(80, $out['confidence']);
    }

    public function testCapAndThinFormCapSpreadTheExcess(): void
    {
        $decision = ['likely' => '1', 'probabilities' => ['1' => 90, '2' => 5], 'other' => 5];

        $out = $this->calibrate($decision, $this->race([1 => 'SP', 2 => null]), 1.0, 60, 50); // no market: cap only
        $this->assertNull($out['market']);
        $this->assertSame(60, $out['probabilities']['1']);
        $this->assertSame(20, $out['probabilities']['2']);   // the 30 excess split 50/50 with "other"
        $this->assertSame(20, $out['other']);

        $out = $this->calibrate($decision, $this->race([1 => null, 2 => null], [1 => 'x2']), 1.0, 60, 50);
        $this->assertSame(50, $out['probabilities']['1']);   // one start only → thin-data cap
        $this->assertSame(100, array_sum($out['probabilities']) + $out['other']);
    }

    public function testLikelyHitCanChangeAfterCalibration(): void
    {
        $out = $this->calibrate(
            ['likely' => '1', 'probabilities' => ['1' => 40, '2' => 35], 'other' => 25],
            $this->race([1 => 15.0, 2 => 2.0, 3 => 3.0]),
        );

        $this->assertSame('2', $out['likely']);
    }

    public function testNoUsableProbabilitiesThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->call('clean', ['probabilities' => ['other' => 1]], $this->tips());
    }

    public function testDecisionFeatureTakesOnlyDecisionModelsAndHasNoDefaultFallback(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ai');
        file_put_contents($path, json_encode(['catalog' => [
            ['id' => 'openai/gpt-x', 'type' => 'text'],
            ['id' => '~typesafe/jev-latest', 'type' => 'decision'],
        ]]));
        $settings = new AiSettingsService($path, [
            'default'      => ['label' => 'Default'],
            'tip_decision' => ['label' => 'Decision', 'type' => 'decision'],
        ]);

        try {
            $settings->setAssignments(['default' => 'openai/gpt-x']);
            $this->assertNull($settings->modelFor('tip_decision'));

            $settings->setAssignments(['default' => 'openai/gpt-x', 'tip_decision' => '~typesafe/jev-latest']);
            $this->assertSame('~typesafe/jev-latest', $settings->modelFor('tip_decision'));

            $this->expectException(InvalidArgumentException::class);
            $settings->setAssignments(['default' => 'openai/gpt-x', 'tip_decision' => 'openai/gpt-x']);
        } finally {
            @unlink($path);
        }
    }
}
