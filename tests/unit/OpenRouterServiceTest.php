<?php

use App\Libraries\AiSettingsService;
use App\Libraries\OpenRouterKeyService;
use App\Libraries\OpenRouterService;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * No request leaves the machine: send() plays back a list of replies and connection errors.
 *
 * @internal
 */
final class OpenRouterServiceTest extends CIUnitTestCase
{
    /** @param list<ResponseInterface|Throwable> $replies */
    private function service(array $replies): OpenRouterService
    {
        $keys = $this->createStub(OpenRouterKeyService::class);
        $keys->method('key')->willReturn('test-key');
        $settings = $this->createStub(AiSettingsService::class);
        $settings->method('modelFor')->willReturn('test/model');

        $service = new class ($keys, $settings) extends OpenRouterService {
            public array $replies  = [];
            public array $sent     = [];
            protected int $retryDelay = 0;

            protected function send(string $method, string $path, array $options): ResponseInterface
            {
                $this->sent[] = $options['json'] ?? [];
                $next         = array_shift($this->replies);

                return $next instanceof Throwable ? throw $next : $next;
            }
        };
        $service->replies = $replies;

        return $service;
    }

    private function reply(string $content, string $finish = 'stop', int $status = 200): ResponseInterface
    {
        return (new Response(config('App')))->setStatusCode($status)->setBody(json_encode($status === 200
            ? ['choices' => [['message' => ['content' => $content], 'finish_reason' => $finish]], 'usage' => ['total_tokens' => 10, 'cost' => 0.5]]
            : ['error' => ['message' => $content]]));
    }

    private function dropped(): HTTPException
    {
        return HTTPException::forCurlError('35', 'Recv failure: Connection was reset');
    }

    public function testADroppedConnectionIsTriedAgain(): void
    {
        $ai = $this->service([$this->dropped(), $this->dropped(), $this->reply('hello')]);

        $this->assertSame('hello', $ai->chat('race_analysis', [])['content']);
        $this->assertCount(3, $ai->sent);
    }

    public function testGivesUpAfterThreeDroppedConnections(): void
    {
        $ai = $this->service([$this->dropped(), $this->dropped(), $this->dropped(), $this->reply('too late')]);

        $this->expectExceptionMessage('could not be reached');
        $ai->chat('race_analysis', []);
    }

    public function testASlowModelIsNotCalledUnreachableOrAskedAgain(): void
    {
        $ai = $this->service([HTTPException::forCurlError('28', 'Operation timed out after 90001 milliseconds with 0 bytes received'), $this->reply('x')]);

        try {
            $ai->chat('race_analysis', []);
            $this->fail('No exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not answer within', $e->getMessage());
        }
        $this->assertCount(1, $ai->sent);
    }

    public function testJsonIsReadFromFencesInOneRequest(): void
    {
        $ai    = $this->service([$this->reply("Here you go:\n```json\n{\"a\": 1}\n```")]);
        $reply = $ai->chatJson('race_review', [], ['max_tokens' => 100]);

        $this->assertSame(['a' => 1], $reply['data']);
        $this->assertSame(['type' => 'json_object'], $ai->sent[0]['response_format']);
        $this->assertSame([['id' => 'response-healing']], $ai->sent[0]['plugins']);
    }

    public function testBrokenJsonIsAskedForAgainAndUsageIsSummed(): void
    {
        $ai    = $this->service([$this->reply('{"a": "one "two""}'), $this->reply('{"a": 1}')]);
        $reply = $ai->chatJson('race_review', [], ['max_tokens' => 100]);

        $this->assertSame(['a' => 1], $reply['data']);
        $this->assertSame(100, $ai->sent[1]['max_tokens']);
        $this->assertSame(20, $reply['usage']['total_tokens']);
        $this->assertEqualsWithDelta(1.0, $reply['usage']['cost'], 0.0001);
    }

    public function testACutOffAnswerGetsDoubleTheRoom(): void
    {
        $ai = $this->service([$this->reply('{"a": ', 'length'), $this->reply('{"a": 1}')]);

        $this->assertSame(['a' => 1], $ai->chatJson('race_review', [], ['max_tokens' => 100])['data']);
        $this->assertSame(200, $ai->sent[1]['max_tokens']);
    }

    public function testTwoUnreadableAnswersReturnNoData(): void
    {
        $this->assertNull($this->service([$this->reply('sorry'), $this->reply('')])->chatJson('race_review', [])['data']);
    }

    public function testAModelWithoutJsonModeIsAskedWithoutIt(): void
    {
        $ai = $this->service([$this->reply('response_format is not supported', '', 400), $this->reply('{"a": 1}')]);

        $this->assertSame(['a' => 1], $ai->chatJson('race_review', [])['data']);
        $this->assertArrayNotHasKey('response_format', $ai->sent[1]);
    }
}
