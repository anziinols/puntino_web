<?php

namespace App\Controllers;

use App\Libraries\ChatService;
use App\Libraries\ChatTools;
use App\Models\AuditLogModel;
use App\Models\RaceChatModel;
use InvalidArgumentException;
use Throwable;

/**
 * The AI chat on every page (ChatService). Racing data only.
 * POST chat            ask a question (JSON: question, history, page {url, title, text}). On the form guide also race, the id of the
 *                      race: its chat is saved with it, and what was said before is taken from there instead of from the browser
 * GET chat/race?id=    the saved chat of a race (JSON)
 */
class Chat extends BaseController
{
    public function ask()
    {
        if ($this->throttled('chat', 10)) {
            return $this->reply(429, ['error' => 'Too many questions at once. Wait a moment and try again.']);
        }

        session()->close(); // the model and its tools can be slow: do not hold the session lock

        $body  = (array) ($this->request->getJSON(true) ?? []);
        $audit = new AuditLogModel();
        $chats = new RaceChatModel();
        $race  = isset($body['race']) ? self::raceId($body['race']) : '';
        if ($race === null) {
            return $this->reply(422, ['error' => 'Invalid race id.']);
        }
        $saving = $race !== '' && $chats->ready();

        try {
            $started = hrtime(true);
            $result  = (new ChatService())->ask(
                new ChatTools(),
                self::page((array) ($body['page'] ?? [])) + ['race' => $race],
                $saving ? $chats->messages($race) : (array) ($body['history'] ?? []),
                (string) ($body['question'] ?? ''),
            );
            $took = intdiv(hrtime(true) - $started, 1_000_000);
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

        return $this->reply(200, ['answer' => $result['answer'], 'model' => $result['model'], 'at' => gmdate('c'), 'took' => $took]
            + ($saving ? ['saved' => $this->save($race, trim((string) $body['question']), $result, $took)] : []));
    }

    public function race()
    {
        session()->close(); // as in ask()
        $race = self::raceId($this->request->getGet('id'));
        if ($race === null) {
            return $this->reply(422, ['error' => 'Invalid race id.']);
        }
        $chats = new RaceChatModel();
        $ready = $chats->ready();

        return $this->reply(200, ['saving' => $ready, 'messages' => $ready ? $chats->messages($race) : []]);
    }

    /**
     * The page the question was asked on, from the browser, checked. Admin (system) pages are not racing data:
     * their text is dropped here as well as in the browser.
     */
    public static function page(array $page): array
    {
        $str  = static fn ($v, ?int $max = null) => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        $url  = $str($page['url'] ?? '', 300);
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $base = trim((string) parse_url(site_url('/'), PHP_URL_PATH), '/');
        $path = $base !== '' && str_starts_with($path, $base) ? ltrim(substr($path, strlen($base)), '/') : $path;
        $path = preg_replace('#^index\.php/?#', '', $path);

        return [
            'url'   => '/' . $path,
            'title' => $str($page['title'] ?? '', 150),
            'text'  => preg_match('#^admin(/|$)#', $path) ? '' : $str($page['text'] ?? ''),
        ];
    }

    /** The feed's id of a race (a UUID); null = it is none. */
    private static function raceId(mixed $id): ?string
    {
        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? strtolower($id) : null;
    }

    /** @return array{by: ?string}|null who asked; null = it could not be saved: the page still shows the answer */
    private function save(string $race, string $question, array $result, int $took): ?array
    {
        try {
            (new RaceChatModel())->insert([
                'race_id'  => $race,
                'user_id'  => session()->get('user_id'),
                'question' => $question,
                'answer'   => $result['answer'],
                'model'    => mb_substr($result['model'], 0, 150),
                'took_ms'  => $took,
            ]);

            return ['by' => session()->get('name')];
        } catch (Throwable $e) {
            log_message('error', 'AI chat: an answer about race {race} was not saved: {msg}', ['race' => $race, 'msg' => $e->getMessage()]);

            return null;
        }
    }

    private function reply(int $status, array $body)
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body + ['csrf_token' => csrf_hash()]);
    }
}
