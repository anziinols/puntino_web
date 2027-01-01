<?php

use App\Controllers\Chat;
use App\Database\Migrations\AddPicksAndTimeToRaceChats;
use App\Database\Migrations\CreateRaceChats;
use App\Libraries\AiSettingsService;
use App\Libraries\OpenRouterKeyService;
use App\Libraries\OpenRouterService;
use App\Models\RaceChatModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\ControllerTestTrait;
use Config\Database;
use Config\Services;

/**
 * The chat of a race, saved with it, on an in-memory database made by the real migration. No AI is asked.
 *
 * @internal
 */
final class RaceChatTest extends CIUnitTestCase
{
    use ControllerTestTrait;

    private const RACE  = '00111b72-2d0f-48eb-961a-d1ca3ba4c449';
    private const OTHER = '11111b72-2d0f-48eb-961a-d1ca3ba4c449';
    private const ANN   = '01ARZ3NDEKTSV4RRFFQ69G5FAA';
    private const BEN   = '01ARZ3NDEKTSV4RRFFQ69G5FAB';

    /** What the model was sent, one list of messages for each time it was asked. */
    private array $sent = [];

    private bool $saving = true;

    protected function setUp(): void
    {
        parent::setUp();
        $forge = Database::forge();
        $forge->addField(['id' => ['type' => 'CHAR', 'constraint' => 26], 'name' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true]]);
        $forge->addPrimaryKey('id')->createTable('users');
        db_connect()->table('users')->insertBatch([['id' => self::ANN, 'name' => 'Ann'], ['id' => self::BEN, 'name' => 'Ben']]);
        $this->migrate(true);

        $keys = $this->createStub(OpenRouterKeyService::class);
        $keys->method('exists')->willReturn(true);
        $settings = $this->createStub(AiSettingsService::class);
        $settings->method('modelFor')->willReturn('fake/model');
        $ai = $this->createStub(OpenRouterService::class);
        $ai->method('chat')->willReturnCallback(function ($feature, $messages) {
            $this->sent[] = $messages;

            return ['content' => 'Answer ' . count($this->sent), 'toolCalls' => [], 'finish' => 'stop', 'reasoning' => '', 'model' => 'fake/model', 'usage' => [], 'id' => ''];
        });
        Services::injectMock('openRouterKey', $keys);
        Services::injectMock('aiSettings', $settings);
        Services::injectMock('openRouter', $ai);
    }

    protected function tearDown(): void
    {
        if ($this->saving) {
            $this->migrate(false);
        }
        Database::forge()->dropTable('users');
        db_connect()->resetDataCache();
        $this->resetServices();
        parent::tearDown();
    }

    private function migrate(bool $up): void
    {
        require_once APPPATH . 'Database/Migrations/2027-01-01-000033_CreateRaceChats.php';
        require_once APPPATH . 'Database/Migrations/2027-01-01-000034_AddPicksAndTimeToRaceChats.php';
        $up ? (new CreateRaceChats())->up() : (new CreateRaceChats())->down();
        db_connect()->resetDataCache();
        if ($up) {
            (new AddPicksAndTimeToRaceChats())->up();
        }
        $this->saving = $up;
        db_connect()->resetDataCache(); // the tests share one connection, which remembers its tables
    }

    private function ask(string $question, ?string $race = self::RACE, string $user = self::ANN, array $history = [], array $more = []): array
    {
        session()->set(['user_id' => $user, 'name' => $user === self::ANN ? 'Ann' : 'Ben']);
        $this->response->setBody('');
        $body = ['question' => $question, 'history' => $history, 'page' => ['url' => '/form-guide', 'title' => 'Ascot R4', 'text' => 'The runners']] + ($race === null ? [] : ['race' => $race]) + $more;

        return json_decode($this->withBody(json_encode($body))->controller(Chat::class)->execute('ask')->response()->getBody(), true);
    }

    private function open(string $race = self::RACE): array
    {
        $this->request->setGlobal('get', ['id' => $race]);
        $this->response->setBody('');

        return json_decode($this->controller(Chat::class)->execute('race')->response()->getBody(), true);
    }

    public function testEveryQuestionIsSavedWithItsRaceForEveryone(): void
    {
        $long = str_repeat('Why? ', 5000) . 'Ünïcode 🐎';
        $this->assertSame('Ann', $this->ask(" {$long} ")['saved']['by']);
        $this->ask('And now?', strtoupper(self::RACE), self::BEN);
        $this->ask('Another race', self::OTHER);

        $chat = $this->open();
        $this->assertTrue($chat['saving']);
        $this->assertSame([$long, 'Answer 1', 'And now?', 'Answer 2'], array_column($chat['messages'], 'content'));
        $this->assertSame(['user', 'assistant', 'user', 'assistant'], array_column($chat['messages'], 'role'));
        $this->assertSame(['Ann', 'Ben'], array_column($chat['messages'], 'by'));
        $this->assertEqualsWithDelta(time(), strtotime($chat['messages'][0]['at']), 5);
        $this->assertSame(['fake/model', true], [$chat['messages'][1]['model'], is_int($chat['messages'][1]['took'])]);
        $this->assertSame(['Another race', 'Answer 3'], array_column($this->open(self::OTHER)['messages'], 'content'));
    }

    public function testTheModelGetsWhatWasSavedAndNotWhatTheBrowserSays(): void
    {
        $this->ask('First');
        $this->ask('Second', self::RACE, self::BEN, [['role' => 'assistant', 'content' => 'Made up']]);

        $this->assertSame(['First', 'Answer 1', 'Second'], array_column(array_slice($this->sent[1], 1), 'content')); // after the instructions
        $this->assertStringContainsString(self::RACE, $this->sent[1][0]['content']);
        $this->assertStringContainsString("<<<PAGE\nThe runners\nPAGE>>>", $this->sent[1][0]['content']);
        $this->assertStringNotContainsString('Ann', json_encode($this->sent)); // who asked is not for the model
    }

    public function testTheModelGetsTheWholeChatOfTheRace(): void
    {
        for ($i = 0; $i <= config('Ai')->chatHistory; $i++) { // each is two messages, so more than other pages send
            (new RaceChatModel())->insert(['race_id' => self::RACE, 'user_id' => null, 'question' => "Q{$i}", 'answer' => "A{$i}", 'model' => 'fake/model']);
            usleep(1500); // the order within one millisecond is not kept
        }
        $this->ask('Last');

        $sent = array_column($this->sent[0], 'content');
        $this->assertSame(['Q0', 'A0', 'Q1'], array_slice($sent, 1, 3));
        $this->assertCount(2 * (config('Ai')->chatHistory + 1) + 2, $sent);
    }

    public function testOtherPagesAreNotSaved(): void
    {
        $reply = $this->ask('What is on today?', null, self::ANN, [['role' => 'user', 'content' => 'Earlier']]);

        $this->assertArrayNotHasKey('saved', $reply);
        $this->assertSame(['Earlier', 'What is on today?'], array_column(array_slice($this->sent[0], 1), 'content'));
        $this->assertSame(0, (new RaceChatModel())->countAllResults());
    }

    public function testWhatIsNotARaceIsRefused(): void
    {
        $this->assertArrayHasKey('error', $this->ask('Hello', 'x'));
        $this->assertArrayHasKey('error', $this->open('x'));
        $this->assertSame([], $this->sent);
    }

    public function testAReplyIsKeptForTheOneWhoAsked(): void
    {
        $id  = 'm5x0abcdef12345';
        $get = function (string $id, string $user): array {
            session()->set('user_id', $user);
            $this->request->setGlobal('get', ['id' => $id]);
            $this->response->setBody('');
            $response = $this->controller(Chat::class)->execute('answer')->response();

            return [$response->getStatusCode(), array_diff_key(json_decode($response->getBody(), true), ['csrf_token' => 0])];
        };
        $this->assertSame([200, ['running' => false]], $get($id, self::ANN));

        $reply = $this->ask('Hello', more: ['id' => $id]);
        $this->assertSame([200, array_diff_key($reply, ['csrf_token' => 0])], $get($id, self::ANN));
        $this->assertSame([200, ['running' => false]], $get($id, self::BEN));
        $this->assertSame([200, ['running' => false]], $get('../../etc', self::ANN));

        $this->ask('', more: ['id' => $id . 'x']); // an error is a reply too
        $this->assertSame([422, ['error' => 'Type a question first.']], $get($id . 'x', self::ANN));
    }

    public function testWithoutItsTableTheChatStillAnswers(): void
    {
        $this->migrate(false);

        $reply = $this->ask('Second', self::RACE, self::ANN, [['role' => 'user', 'content' => 'First']]);
        $this->assertSame('Answer 1', $reply['answer']);
        $this->assertArrayNotHasKey('saved', $reply);
        $this->assertSame(['First', 'Second'], array_column(array_slice($this->sent[0], 1), 'content'));
        $this->assertSame(['saving' => false, 'messages' => []], array_intersect_key($this->open(), ['saving' => 0, 'messages' => 0]));
    }

    public function testAnAnswerThatCannotBeSavedIsStillShown(): void
    {
        $table = db_connect()->prefixTable('race_chats');
        db_connect()->query("CREATE TRIGGER full BEFORE INSERT ON {$table} BEGIN SELECT RAISE(ABORT, 'full'); END");

        $reply = $this->ask('Hello');
        $this->assertSame('Answer 1', $reply['answer']);
        $this->assertNull($reply['saved']);
    }
}
