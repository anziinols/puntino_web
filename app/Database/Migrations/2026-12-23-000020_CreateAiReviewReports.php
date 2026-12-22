<?php

namespace App\Database\Migrations;

use App\Models\AiReviewReportModel;
use CodeIgniter\Database\Migration;

/**
 * Reports of the review analysis (ReviewAnalysisService): how the tips are doing and suggested system improvements.
 * They used to be saved with the guideline versions (ai_guidelines.report), so the newest one there is copied over.
 */
class CreateAiReviewReports extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'           => ['type' => 'CHAR', 'constraint' => 26],
            'report'       => ['type' => 'MEDIUMTEXT'],                                   // JSON: range, stats, assessments, improvements
            'review_count' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],      // reviews it was made from
            'model'        => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'tokens'       => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'cost'         => ['type' => 'DECIMAL', 'constraint' => '12,6', 'null' => true],
            'created_by'   => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
            'updated_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('ai_review_reports');

        $old    = $this->db->table('ai_guidelines')->like('report', '"analysis_assessment"')->orderBy('id', 'DESC')->get(1)->getRowArray();
        $report = json_decode((string) ($old['report'] ?? ''), true);

        if (is_array($report) && isset($report['stats'])) {
            $at = $report['checked']['at'] ?? $report['range']['to'] ?? $old['created_at'];
            $this->db->table('ai_review_reports')->insert([
                'id'           => AiReviewReportModel::newUlid(),
                'report'       => json_encode(array_intersect_key($report, array_flip(['range', 'stats', 'analysis_assessment', 'market_assessment', 'improvements'])),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'review_count' => $report['checked']['reviews'] ?? $old['review_count'],
                'model'        => $old['model'],
                'created_by'   => $old['created_by'],
                'created_at'   => $at,
                'updated_at'   => $at,
            ]);
        }
    }

    public function down()
    {
        $this->forge->dropTable('ai_review_reports');
    }
}
