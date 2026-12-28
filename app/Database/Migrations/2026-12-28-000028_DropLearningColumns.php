<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What the removed guidelines, past-race notes and post-race reviews kept with each saved analysis: drop those columns of
 * race_analyses, and the indexes on them. Rolling back adds the columns again, empty; their contents are only in a backup
 * made before.
 */
class DropLearningColumns extends Migration
{
    public function up()
    {
        $this->forge->dropColumn('race_analyses', ['guideline_id', 'case_ids', 'review', 'review_model', 'review_tokens', 'review_cost',
            'reviewed_at', 'review_attempts']);
    }

    public function down()
    {
        foreach ([
            '2026-12-14-000008' => 'AddReviewToRaceAnalyses',
            '2026-12-16-000012' => 'AddLearningToRaceAnalyses',
            '2026-12-17-000014' => 'AddCaseIdsToRaceAnalyses',
        ] as $version => $name) {
            $class = __NAMESPACE__ . '\\' . $name;
            if (! class_exists($class, false)) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . "{$version}_{$name}.php";
            }
            (new $class($this->forge))->up();
        }
    }
}
