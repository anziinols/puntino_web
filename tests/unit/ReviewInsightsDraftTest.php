<?php

use App\Libraries\AiFeatureService;
use App\Libraries\OpenRouterService;
use App\Libraries\ReviewInsightsService;
use App\Models\AiGuidelineModel;
use App\Models\RaceAnalysisModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Additional context and the drafts made from it. Uses a temporary settings file and a fake AI: never the live ones.
 *
 * @internal
 */
final class ReviewInsightsDraftTest extends CIUnitTestCase
{
    private const FEATURE = ReviewInsightsService::FEATURE;

    private string $path;
    private AiFeatureService $features;
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->path     = tempnam(sys_get_temp_dir(), 'aif');
        $this->features = new AiFeatureService();
        $this->setPrivateProperty($this->features, 'settingsPath', $this->path);
        $this->setPrivateProperty($this->features, 'filesDir', $this->path . '-files' . DIRECTORY_SEPARATOR);
        file_put_contents($this->path, '{}');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    private function service(array $answer): ReviewInsightsService
    {
        $ai = $this->createStub(OpenRouterService::class);
        $ai->method('chat')->willReturnCallback(function ($feature, $messages) use ($answer) {
            $this->sent = $messages;

            return ['content' => json_encode($answer), 'finish' => 'stop', 'reasoning' => '', 'model' => 'fake', 'usage' => []];
        });
        $model = $this->createMock(AiGuidelineModel::class);
        $model->method('current')->willReturn(['id' => 'X', 'guidelines' => json_encode([['text' => 'Old rule', 'applies_to' => 'T', 'support' => 4]]), 'report' => null]);
        $model->expects($this->never())->method('insert'); // a draft is never saved by itself

        return new ReviewInsightsService($ai, $this->features, $model, $this->createStub(RaceAnalysisModel::class));
    }

    public function testContextAndPromptAreSavedIndependently(): void
    {
        $before = $this->features->fingerprint(self::FEATURE);
        $this->features->saveContext(self::FEATURE, "  Line one\r\nLine two ");
        $this->assertNotSame($before, $this->features->fingerprint(self::FEATURE));
        $this->features->save(self::FEATURE, false, 'My prompt');

        $s = $this->features->settings(self::FEATURE);
        $this->assertSame(["Line one\nLine two", 'My prompt', false], [$s['context'], $s['prompt'], $s['enabled']]);

        $this->features->saveContext(self::FEATURE, '');
        $s = $this->features->settings(self::FEATURE);
        $this->assertSame(['', 'My prompt', false], [$s['context'], $s['prompt'], $s['enabled']]);
        $this->assertSame([], $this->features->contextParts(self::FEATURE));
    }

    public function testTooLongContextIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->features->saveContext(self::FEATURE, str_repeat('x', AiFeatureService::CONTEXT_MAX + 1));
    }

    public function testGuidelineDraftUsesTheContextAndStaysOnOneLineEach(): void
    {
        $this->features->saveContext(self::FEATURE, 'Rail is out at Randwick');
        $draft = $this->service(['guidelines' => [
            ['text' => 'Old rule', 'applies_to' => 'T'],
            ['text' => "New\nrule", 'applies_to' => 'G', 'distance' => 'short'],
        ], 'summary' => 'Added one'])->draftGuidelines();

        $this->assertSame(['text' => "[T] Old rule\n[G short] New rule", 'summary' => 'Added one'], $draft);
        $this->assertStringContainsString('Rail is out at Randwick', json_encode($this->sent));
        $this->assertStringContainsString('Old rule', json_encode($this->sent));
    }

    public function testPromptDraft(): void
    {
        $this->features->saveContext(self::FEATURE, 'Focus on greyhounds');
        $this->assertSame(['text' => "New\nprompt", 'summary' => ''], $this->service(['prompt' => "New\nprompt "])->draftPrompt());
    }

    public function testNoContextMeansNoDraft(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service([])->draftPrompt();
    }
}
