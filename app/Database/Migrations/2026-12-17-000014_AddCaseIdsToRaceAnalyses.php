<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * case_ids: the reviewed past races whose case notes were added to the analysis prompt (PastCases), as a JSON list of
 * race_analyses ids; null = none were shown. The Analysis page compares analyses made with and without them.
 */
class AddCaseIdsToRaceAnalyses extends Migration
{
    public function up()
    {
        $this->forge->addColumn('race_analyses', [
            'case_ids' => ['type' => 'TEXT', 'null' => true, 'after' => 'guideline_id'],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('race_analyses', 'case_ids');
    }
}
