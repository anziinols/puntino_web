<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * Versions of the guidelines learned from post-race reviews (see ReviewInsightsService).
 * The newest row is the one attached to race analyses. ULIDs sort by time, so id order = age.
 */
class AiGuidelineModel extends Model
{
    use HasUlid;

    protected $table         = 'ai_guidelines';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'guidelines', 'summary', 'report','review_count', 'model', 'tokens', 'cost', 'created_by'];
    protected $useTimestamps = true;

    /** The guidelines in use, or null when none have been made yet. */
    public function current(): ?array
    {
        return $this->orderBy('id', 'DESC')->first();
    }

    /** Every version's guidelines, oldest first (model null = edited by hand). */
    public function lists(): array
    {
        return $this->select('id, guidelines, model, created_at')->orderBy('id', 'ASC')->findAll();
    }

    /** Older versions, newest first (without the guideline text). */
    public function history(int $limit = 10): array
    {
        return $this->select('ai_guidelines.id, summary, review_count, model, tokens, cost, ai_guidelines.created_at, users.name AS created_by_name, users.username AS created_by_username')
            ->join('users', 'users.id = ai_guidelines.created_by', 'left')
            ->orderBy('ai_guidelines.id', 'DESC')
            ->findAll($limit);
    }
}
