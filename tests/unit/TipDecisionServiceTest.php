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
