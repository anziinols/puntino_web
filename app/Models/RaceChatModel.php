<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * The AI chat of every race, kept with its form guide (Chat controller): a question with its answer per row, and the AI's own top 3
 * with it while the race was open. It belongs to the race, so it is the same for everyone who opens it. All times are UTC.
 */
class RaceChatModel extends Model
{
    use HasUlid;

    protected $table         = 'race_chats';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['id', 'race_id', 'user_id', 'question', 'answer', 'model', 'took_ms', 'picks'];
    protected $useTimestamps = true;
    protected $updatedField  = '';

    /** False until the migrations of the table have been run. */
    public function ready(): bool
    {
        return $this->db->tableExists($this->table) && $this->db->fieldExists('picks', $this->table);
    }

    /**
     * The chat of a race as messages, oldest first: what the page shows, and what the model is given of it (ChatService::history()).
     *
     * @return list<array{role: string, content: string, at: string, by?: ?string, model?: string, took?: ?int, picks?: ?list<int>}>
     *     at = when it was asked or answered; by = who asked, null when the account is gone; took = how long the answer took in
     *     milliseconds, null = not known; picks = the AI's own top 3 with an answer, likeliest first, null = none
     */
    public function messages(string $raceId): array
    {
        $rows = $this->select('race_chats.question, race_chats.answer, race_chats.model, race_chats.took_ms, race_chats.picks, race_chats.created_at, users.name')
            ->join('users', 'users.id = race_chats.user_id', 'left')
            ->where('race_chats.race_id', $raceId)
            ->orderBy('race_chats.id', 'ASC')
            ->findAll();

        $messages = [];
        foreach ($rows as $row) {
            $at         = strtotime($row['created_at'] . ' UTC'); // it is saved once it is answered
            $took       = $row['took_ms'] === null ? null : (int) $row['took_ms'];
            $messages[] = ['role' => 'user', 'content' => $row['question'], 'by' => $row['name'], 'at' => gmdate('c', $at - intdiv($took ?? 0, 1000))];
            $messages[] = ['role' => 'assistant', 'content' => $row['answer'], 'model' => $row['model'], 'took' => $took, 'picks' => json_decode((string) $row['picks'], true), 'at' => gmdate('c', $at)];
        }

        return $messages;
    }

    /**
     * The AI's picks for every race it gave any for: the last ones before the race was closed.
     *
     * @return array<string, array{picks: list<int>, model: string, at: string}> by race id; picks = likeliest first, at = when (UTC)
     */
    public function picks(): array
    {
        $picks = [];
        foreach ($this->select('race_id, picks, model, created_at')->where('picks IS NOT NULL')->orderBy('id', 'ASC')->findAll() as $row) {
            $picks[$row['race_id']] = ['picks' => json_decode($row['picks'], true), 'model' => $row['model'], 'at' => $row['created_at']]; // a later one takes its place
        }

        return $picks;
    }
}
