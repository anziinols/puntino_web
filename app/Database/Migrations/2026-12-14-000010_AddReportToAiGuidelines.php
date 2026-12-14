<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Learnings from reviews: the performance report saved with each guidelines version —
 * measured stats for the analysis AI and the tip decision model, the AI's assessment of each,
 * and suggested system improvements (JSON).
 */
class AddReportToAiGuidelines extends Migration
{
    public function up()
    {
        $this->forge->addColumn('ai_guidelines', [
            'report' => ['type' => 'MEDIUMTEXT', 'null' => true, 'after' => 'summary'],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('ai_guidelines', 'report');
    }
}
