<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The AI race analysis was removed from the app: drop the saved analyses, and the notifications, which only told that a saved
 * analysis could be run again with odds. Rolling back recreates both tables empty; their rows are only in a backup made before.
 */
class DropRaceAnalyses extends Migration
{
    public function up()
    {
        // notifications refers to race_analyses, so it goes first
        $this->forge->dropTable('notifications', true);
        $this->forge->dropTable('race_analyses', true);
    }

    public function down()
    {
        foreach ([
            '2026-12-13-000005' => 'CreateRaceAnalyses',
            '2026-12-13-000007' => 'AddOutcomeToRaceAnalyses',
            '2026-12-14-000011' => 'AddPreRaceToRaceAnalyses',
            '2026-12-25-000024' => 'CreateNotifications',
        ] as $version => $name) {
            $class = __NAMESPACE__ . '\\' . $name;
            if (! class_exists($class, false)) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . "{$version}_{$name}.php";
            }
            (new $class($this->forge))->up();
        }
    }
}
