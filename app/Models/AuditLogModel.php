<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;
use Throwable;

/**
 * Admin audit trail. Writing a row never throws: an audit problem must not
 * break the action being recorded, so failures go to the application log.
 */
class AuditLogModel extends Model
{
    use HasUlid;

    public const MIGRATION_ACTIONS = ['migrate', 'rollback', 'refresh', 'backup', 'import'];
    /** ai_review, ai_insights and ai_checklist are of features removed in December 2026: their old rows still show. */
    public const AI_ACTIONS        = ['ai_key', 'ai_models', 'ai_model', 'ai_test', 'ai_feature', 'ai_analysis', 'ai_review', 'ai_insights', 'ai_chat', 'ai_checklist'];
    public const UPDATE_ACTIONS    = ['self_update', 'update_branch', 'git_credential'];

    protected $table         = 'admin_audit_logs';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'user_id', 'action', 'subject', 'result', 'message', 'ip_address'];
    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = '';

    public function record(string $action, bool $success, string $message, ?string $subject = null): void
    {
        try {
            $this->insert([
                'user_id'    => session()->get('user_id') ?: null,
                'action'     => $action,
                'subject'    => $subject === null ? null : mb_substr($subject, 0, 255),
                'result'     => $success ? 'success' : 'error',
                'message'    => mb_substr($message, 0, 2000),
                'ip_address' => service('request')->getIPAddress(),
            ]);
        } catch (Throwable $e) {
            log_message('error', 'Audit write failed ({action}): {msg}', ['action' => $action, 'msg' => $e->getMessage()]);
        }
    }

    /** Newest rows first for the given actions, with the acting user's username. */
    public function recent(array $actions, int $limit = 100): array
    {
        try {
            return $this->select('admin_audit_logs.*, users.username')
                ->join('users', 'users.id = admin_audit_logs.user_id', 'left')
                ->whereIn('admin_audit_logs.action', $actions)
                ->orderBy('admin_audit_logs.created_at', 'DESC')
                ->orderBy('admin_audit_logs.id', 'DESC')
                ->findAll($limit);
        } catch (Throwable) {
            return []; // table missing before its migration has run
        }
    }
}
