<?php

namespace App\Database\Migrations;

use App\Database\SafeMigration;

/**
 * What the AI gives beside its own top 3 (race_chats.picks), best first, as JSON ("[4,8]"): dangers, the runners that could beat its
 * top 3, and roughies, runners at long odds with a real chance of finishing in the first three. NULL = no picks with this answer,
 * or from before it was asked for them; [] = it named none.
 */
class AddDangersAndRoughiesToRaceChats extends SafeMigration
{
    public function up()
    {
        $this->safeAddColumn('race_chats', 'dangers', ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true, 'after' => 'picks']);
        $this->safeAddColumn('race_chats', 'roughies', ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true, 'after' => 'dangers']);
    }

    public function down()
    {
        $this->safeDropColumn('race_chats', 'roughies');
        $this->safeDropColumn('race_chats', 'dangers');
    }
}
