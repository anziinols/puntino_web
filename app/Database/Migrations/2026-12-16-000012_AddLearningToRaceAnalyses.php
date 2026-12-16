<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Closing the review → guideline loop:
 * - guideline_id: the ai_guidelines version that was attached to the analysis prompt (null = none), so
 *   accuracy can be measured per guideline version (ReviewInsightsService::versionStats()).
 * - review_attempts: failed automatic reviews (spark reviews:auto), so a race the AI keeps failing on
 *   is not retried, and paid for, on every run.
 */
class AddLearningToRaceAnalyses extends Migration
{
    public function up()
    {
        $this->forge->addColumn('race_analyses', [
            'guideline_id'    => ['type' => 'CHAR', 'constraint' => 26, 'null' => true, 'after' => 'model'],
            'review_attempts' => ['type' => 'INT', 'unsigned' => true, 'default' => 0, 'after' => 'reviewed_at'],
        ]);

        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('race_analyses') . ' ADD INDEX race_analyses_guideline_id (guideline_id)');
    }

    public function down()
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('race_analyses') . ' DROP INDEX race_analyses_guideline_id');
        $this->forge->dropColumn('race_analyses', ['guideline_id', 'review_attempts']);
    }
}
