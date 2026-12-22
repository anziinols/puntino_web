<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** Reports of the review analysis (see ReviewAnalysisService). ULIDs sort by time, so id order = age. */
class AiReviewReportModel extends Model
{
    use HasUlid;

    protected $table         = 'ai_review_reports';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'report', 'review_count', 'model', 'tokens', 'cost', 'created_by'];
    protected $useTimestamps = true;

    public function latest(): ?array
    {
        return $this->orderBy('id', 'DESC')->first();
    }
}
