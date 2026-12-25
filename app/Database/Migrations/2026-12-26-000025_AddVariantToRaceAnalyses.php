<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * A race can keep more than one saved analysis per user: made with odds, made without them, and the merger of the two
 * (RaceAnalysisModel::VARIANTS). Existing analyses made without odds are marked as such; all others had odds.
 */
class AddVariantToRaceAnalyses extends Migration
{
    private const OLD_KEY = 'user_id_source_race_id';
    private const NEW_KEY = 'user_id_source_race_id_variant';

    public function up()
    {
        $this->forge->addColumn('race_analyses', [
            'variant' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => false, 'default' => 'odds', 'after' => 'race_id'],
        ]);
        $this->db->table('race_analyses')->like('analysis', '"baseline":"ai"')->update(['variant' => 'no_odds']);

        // The new key first: the foreign key on user_id needs an index that starts with it at all times
        $this->forge->addUniqueKey(['user_id', 'source', 'race_id', 'variant'], self::NEW_KEY);
        $this->forge->processIndexes('race_analyses');
        $this->forge->dropKey('race_analyses', self::OLD_KEY, false);
    }

    public function down()
    {
        $twice = $this->db->table('race_analyses')->select('race_id')->groupBy(['user_id', 'source', 'race_id'])->having('COUNT(*) >', 1)->countAllResults();
        if ($twice > 0) {
            throw new RuntimeException("Not rolled back: {$twice} race(s) have more than one saved analysis, and the old table can hold only one. Delete the extra ones on Saved races first.");
        }

        $this->forge->addUniqueKey(['user_id', 'source', 'race_id'], self::OLD_KEY);
        $this->forge->processIndexes('race_analyses');
        $this->forge->dropKey('race_analyses', self::NEW_KEY, false);
        $this->forge->dropColumn('race_analyses', 'variant');
    }
}
