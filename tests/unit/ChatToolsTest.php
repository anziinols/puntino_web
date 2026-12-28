<?php

use App\Libraries\ChatTools;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ChatToolsTest extends CIUnitTestCase
{
    public function testToolsAreRacingDataOnly(): void
    {
        $names = array_map(static fn ($t) => $t['function']['name'], ChatTools::definitions());

        $this->assertSame(['list_meetings', 'get_race_card'], $names);
        foreach ($names as $name) {
            $this->assertDoesNotMatchRegularExpression('/user|audit|setting|key/i', $name);
        }
    }

    public function testUnknownToolsAndBadIdsComeBackAsErrorsForTheModel(): void
    {
        $tools = new ChatTools();

        $this->assertSame(['error' => 'Unknown tool drop_tables.'], json_decode($tools->run('drop_tables', '{}'), true));
        $this->assertArrayHasKey('error', json_decode($tools->run('get_race_card', '{"race_id":"../etc"}'), true));
        $this->assertArrayHasKey('error', json_decode($tools->run('list_meetings', 'not json'), true));
    }
}
