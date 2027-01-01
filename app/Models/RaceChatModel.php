<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * The AI chat of every race, kept with its form guide (Chat controller): a question with its answer per row. It belongs to the
 * race, so it is the same for everyone who opens it. All times are UTC.
 */
class RaceChatModel extends Model
{
    use HasUlid;

    protected $table         = 'race_chats';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'race_id', 'user_id', 'question', 'answer', 'model'];
    protected $useTimestamps = true;
    protected $updatedField  = '';

    /** False until the migration of the table has been run. */
    public function ready(): bool
    {
        return $this->db->tableExists($this->table);
    }

    /**
     * The chat of a race as messages, oldest first: what the page shows, and what the model is given of it (ChatService::history()).
     *
     * @return list<array{role: string, content: string, by?: ?string, at?: string}> by = who asked, null when the account is gone
     */
    public function messages(string $raceId): array
    {
        $rows = $this->select('race_chats.question, race_chats.answer, race_chats.created_at, users.name')
            ->join('users', 'users.id = race_chats.user_id', 'left')
            ->where('race_chats.race_id', $raceId)
            ->orderBy('race_chats.id', 'ASC')
            ->findAll();

        $messages = [];
        foreach ($rows as $row) {
            $messages[] = ['role' => 'user', 'content' => $row['question'], 'by' => $row['name'], 'at' => gmdate('c', strtotime($row['created_at'] . ' UTC'))];
            $messages[] = ['role' => 'assistant', 'content' => $row['answer']];
        }

        return $messages;
    }
}
