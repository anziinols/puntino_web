<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Scoring a race again used to replace its earlier scoring under the same checklist version. Every run is now kept as
 * a row of its own, so the unique key on race and version becomes an ordinary one.
 */
class KeepEveryChecklistScoring extends Migration
{
    private const KEY = 'source_race_id_version_id';

    public function up()
    {
        $this->forge->dropKey('checklist_scores', self::KEY);
        $this->forge->addKey(['source', 'race_id'], false, false, 'checklist_scores_race');
        $this->forge->processIndexes('checklist_scores');
    }

    /** Going back allows one scoring per race and version again: only the newest of each is kept. */
    public function down()
    {
        $table = $this->db->prefixTable('checklist_scores');
        $this->db->query("DELETE old FROM {$table} old JOIN {$table} newer
            ON newer.source = old.source AND newer.race_id = old.race_id AND newer.version_id = old.version_id AND newer.id > old.id");
        $this->forge->dropKey('checklist_scores', 'checklist_scores_race');
        $this->forge->addKey(['source', 'race_id', 'version_id'], false, true, self::KEY);
        $this->forge->processIndexes('checklist_scores');
    }
}
