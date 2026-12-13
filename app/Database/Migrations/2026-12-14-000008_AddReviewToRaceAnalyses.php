<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Post-race AI review of a saved analysis (feature: race_review): why the tips hit or missed,
 * and recommendations, kept for future reference and for improving the analysis prompts.
 * One review per saved analysis; saving a new analysis for the race clears it.
 */
class AddReviewToRaceAnalyses extends Migration
{
    public function up()
    {
        $this->forge->addColumn('race_analyses', [
            'review'        => ['type' => 'MEDIUMTEXT', 'null' => true, 'after' => 'checked_at'],                  // JSON
            'review_model'  => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true, 'after' => 'review'],
            'review_tokens' => ['type' => 'INT', 'unsigned' => true, 'default' => 0, 'after' => 'review_model'],
            'review_cost'   => ['type' => 'DECIMAL', 'constraint' => '12,6', 'null' => true, 'after' => 'review_tokens'],
            'reviewed_at'   => ['type' => 'DATETIME', 'null' => true, 'after' => 'review_cost'],
        ]);
        $this->forge->addKey('reviewed_at');
        $this->forge->processIndexes('race_analyses');
    }

    public function down()
    {
        $this->forge->dropColumn('race_analyses', ['review', 'review_model', 'review_tokens', 'review_cost', 'reviewed_at']);
    }
}
