<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** Versions of the conditional checklist (ChecklistService). The newest row is in use; ULIDs sort by time. */
class ChecklistVersionModel extends Model
{
    use HasUlid;

    protected $table         = 'checklist_versions';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'items', 'summary', 'model', 'created_by'];
    protected $useTimestamps = true;

    public function current(): ?array
    {
        return $this->orderBy('id', 'DESC')->first();
    }

    /** Every version's id and items, oldest first (for matching saved scores to their questions, and numbering versions). */
    public function allItems(): array
    {
        return $this->select('id, items')->orderBy('id', 'ASC')->findAll();
    }

    /** Newest first, with who saved each one. */
    public function history(int $limit = 10): array
    {
        return $this->select('checklist_versions.id, summary, model, checklist_versions.created_at, users.name AS created_by_name, users.username AS created_by_username')
            ->join('users', 'users.id = checklist_versions.created_by', 'left')
            ->orderBy('checklist_versions.id', 'DESC')
            ->findAll($limit);
    }
}
