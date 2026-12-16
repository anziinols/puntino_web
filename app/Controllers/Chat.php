<?php

namespace App\Controllers;

use App\Libraries\AnalysisStats;
use App\Libraries\ChatService;
use App\Libraries\ChatTools;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use Throwable;

/**
 * The AI chat on every page (ChatService). Racing data only.
 * POST chat         ask a question (JSON: question, history, page {url, title, text}, race = optional saved analysis id)
 * GET chat/races    the user's saved analyses for the race picker (?q= searches race and meeting)
 */
class Chat extends BaseController
{
    public function ask()
    {
        if ($this->throttled('chat', 10)) {
            return $this->reply(429, ['error' => 'Too many questions at once. Wait a moment and try again.']);
        }

        $userId = (string) session()->get('user_id');
        session()->close(); // the model and its tools can be slow: do not hold the session lock

        $body  = (array) ($this->request->getJSON(true) ?? []);
        $audit = new AuditLogModel();
        $race  = null;

        if (is_string($raceId = $body['race'] ?? null) && $raceId !== '') {
            $race = preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $raceId) ? (new RaceAnalysisModel())->chatRace($userId, strtoupper($raceId)) : null;
            if ($race === null) {
                return $this->reply(422, ['error' => 'That tagged race was not found among your saved analyses. Remove the tag and try again.']);
            }
        }

        try {
            $result = (new ChatService())->ask(
                new ChatTools($userId),
                self::page((array) ($body['page'] ?? [])),
                (array) ($body['history'] ?? []),
                (string) ($body['question'] ?? ''),
                $race,
            );
        } catch (InvalidArgumentException $e) {
            return $this->reply(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            log_message('error', 'AI chat failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_chat', false, 'AI chat failed: ' . mb_substr($e->getMessage(), 0, 300));

            return $this->reply(502, ['error' => 'The AI could not answer: ' . mb_substr($e->getMessage(), 0, 300)]);
        }

        $audit->record('ai_chat', true, "AI chat · {$result['model']}, {$result['tokens']} tokens"
            . ($result['cost'] !== null ? ', $' . round($result['cost'], 6) : '')
            . ($result['tools'] ? ', data read: ' . implode(', ', array_unique($result['tools'])) : '') . '.');

        return $this->reply(200, ['answer' => $result['answer'], 'model' => $result['model']]);
    }

    public function races()
    {
        $userId = (string) session()->get('user_id');
        session()->close();

        $search = mb_substr(trim((string) $this->request->getGet('q')), 0, 60);
        $rows   = (new RaceAnalysisModel())->chatRaces($userId, $search);

        return $this->reply(200, ['races' => array_map(static fn (array $r) => [
            'id'     => $r['id'],
            'label'  => ChatService::raceLabel($r),
            'type'   => AnalysisStats::DISCIPLINES[$r['discipline']] ?? '',
            'model'  => $r['model'],
            'status' => $r['reviewed_at'] ? 'reviewed' : ($r['settled_at'] ? 'result in' : 'no result yet'),
        ], $rows)]);
    }

    /**
     * The page the question was asked on, from the browser, checked. Admin (system) pages are not racing data:
     * their text is dropped here as well as in the browser.
     */
    public static function page(array $page): array
    {
        $str  = static fn ($v, int $max) => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        $url  = $str($page['url'] ?? '', 300);
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $base = trim((string) parse_url(site_url('/'), PHP_URL_PATH), '/');
        $path = $base !== '' && str_starts_with($path, $base) ? ltrim(substr($path, strlen($base)), '/') : $path;
        $path = preg_replace('#^index\.php/?#', '', $path);

        return [
            'url'   => '/' . $path,
            'title' => $str($page['title'] ?? '', 150),
            'text'  => preg_match('#^admin(/|$)#', $path) ? '' : $str($page['text'] ?? '', config('Ai')->chatPageChars),
        ];
    }

    private function reply(int $status, array $body)
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body + ['csrf_token' => csrf_hash()]);
    }
}
