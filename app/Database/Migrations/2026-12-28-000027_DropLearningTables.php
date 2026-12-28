<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Guidelines, post-race reviews, winner profiles and the checklist were removed from the app: drop their tables. The
 * migrations that created them stay, so databases that already ran them keep a complete history. Rolling back recreates
 * the tables empty; their rows are only in a backup made before.
 */
class DropLearningTables extends Migration
{
    public function up()
    {
        // checklist_scores refers to checklist_versions, so it goes first
        foreach (['checklist_scores', 'checklist_versions', 'race_profiles', 'ai_review_reports', 'ai_guidelines'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }

    public function down()
    {
        foreach ([
            '2026-12-14-000009' => 'CreateAiGuidelines',
            '2026-12-14-000010' => 'AddReportToAiGuidelines',
            '2026-12-16-000013' => 'CreateRaceProfiles',
            '2026-12-22-000019' => 'CreateChecklists',
            '2026-12-23-000020' => 'CreateAiReviewReports',
            '2026-12-23-000021' => 'KeepEveryChecklistScoring',
        ] as $version => $name) {
            $class = __NAMESPACE__ . '\\' . $name;
            if (! class_exists($class, false)) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . "{$version}_{$name}.php";
            }
            (new $class($this->forge))->up();
        }
    }
}
