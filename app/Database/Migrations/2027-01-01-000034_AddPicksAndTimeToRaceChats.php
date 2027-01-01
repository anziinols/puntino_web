<?php

namespace App\Database\Migrations;

use App\Database\SafeMigration;

/**
 * What came with an answer in the chat of a race:
 * - took_ms: how long the AI took, in milliseconds. NULL = answered before this was saved.
 * - picks: the AI's own top 3, given while the race was open, likeliest first ("[1,5,3]"). NULL = none: the race was closed, or the
 *   model gave none. The latest of a race are the AI's picks for it (RaceChatModel::picks()).
 */
class AddPicksAndTimeToRaceChats extends SafeMigration
{
    public function up()
    {
        $this->safeAddColumn('race_chats', 'took_ms', ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'model']);
        $this->safeAddColumn('race_chats', 'picks', ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true, 'after' => 'took_ms']);
    }

    public function down()
    {
        $this->safeDropColumn('race_chats', 'picks');
        $this->safeDropColumn('race_chats', 'took_ms');
    }
}
