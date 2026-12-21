<?php

use App\Libraries\AiFeatureService;
use App\Libraries\ReviewInsightsService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Typed additional context. Uses a temporary settings file, never the live one.
 *
 * @internal
 */
final class ReviewInsightsDraftTest extends CIUnitTestCase
{
    private const FEATURE = ReviewInsightsService::FEATURE;

    private string $path;
    private AiFeatureService $features;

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
}
