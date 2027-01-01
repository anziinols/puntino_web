<?php

namespace App\Controllers;

use App\Libraries\ChatService;
use App\Libraries\ChatTools;
use App\Libraries\ExoticChances;
use App\Libraries\RacingFeeds;
use App\Models\AuditLogModel;
use App\Models\RaceChatModel;
use InvalidArgumentException;
use Throwable;

/**
 * The AI chat on every page (ChatService). Racing data only.
 * POST chat            ask a question (JSON: question, history, page {url, title, text}). On the form guide also race, the id of the
 *                      race: its chat is saved with it, and what was said before is taken from there instead of from the browser.
 *                      While that race is open the AI gives its own top 3, dangers and roughies with every answer, saved to be set against ours (analysis).
 *                      With id, a name the browser makes up for the question, the reply is kept for an hour, and it is finished even
 *                      when the browser is gone: phones cut the connection when another app comes to the front
 * GET chat/answer?id=  the reply to that question: the same as POST chat gave, or running = it is still being answered (JSON)
 * GET chat/race?id=    the saved chat of a race (JSON)
 */
class Chat extends BaseController
{
    /** How long a reply is kept for a browser that lost its connection, and the longest the AI may take, in seconds. */
    private const KEPT = HOUR;

    private const LONGEST = 600;

    public function ask()
    {
        if ($this->throttled('chat', 10)) {
            return $this->reply(429, ['error' => 'Too many questions at once. Wait a moment and try again.']);
        }

        session()->close(); // the model and its tools can be slow: do not hold the session lock
        ignore_user_abort(true);
        set_time_limit(self::LONGEST);

        $body = (array) ($this->request->getJSON(true) ?? []);
        $key  = self::replyKey($body['id'] ?? null);
        if ($key !== null) {
            self::forgetOldReplies();
            cache()->save($key, [200, ['running' => true]], self::KEPT);
        }

        $reply = $this->answered($body);
        if ($key !== null) {
            cache()->save($key, $reply, self::KEPT);
        }

        return $this->reply(...$reply);
    }

    public function answer()
    {
        session()->close(); // as in ask()
        $key = self::replyKey($this->request->getGet('id'));

        return $this->reply(...(($key === null ? null : cache($key)) ?? [200, ['running' => false]])); // not known: it never came here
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

    /**
     * Asks the AI and saves the chat of a race.
     *
     * @return array{0: int, 1: array} the status and the body of the reply: error, or answer, model, at (when it came), took
     *     (milliseconds), and on the form guide saved: who asked, and the AI's own picks; null = it could not be saved
     */
    private function answered(array $body): array
    {
        $audit = new AuditLogModel();

        try {
            $race = isset($body['race']) ? self::raceId($body['race']) : '';
            if ($race === null) {
                throw new InvalidArgumentException('Invalid race id.');
            }
            $chats   = new RaceChatModel();
            $saving  = $race !== '' && $chats->ready();
            $started = hrtime(true);
            $result  = (new ChatService())->ask(
                new ChatTools(),
                self::page((array) ($body['page'] ?? [])) + ['race' => $race, 'runners' => $saving ? self::openRunners($race) : []],
                $saving ? $chats->messages($race) : (array) ($body['history'] ?? []),
                (string) ($body['question'] ?? ''),
            );
            $took = intdiv(hrtime(true) - $started, 1_000_000);
        } catch (InvalidArgumentException $e) {
            return [422, ['error' => $e->getMessage()]];
        } catch (Throwable $e) {
            log_message('error', 'AI chat failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_chat', false, 'AI chat failed: ' . mb_substr($e->getMessage(), 0, 300));

            return [502, ['error' => 'The AI could not answer: ' . mb_substr($e->getMessage(), 0, 300)]];
        }

        $audit->record('ai_chat', true, "AI chat · {$result['model']}, {$result['tokens']} tokens"
            . ($result['cost'] !== null ? ', $' . round($result['cost'], 6) : '')
            . ($result['tools'] ? ', data read: ' . implode(', ', array_unique($result['tools'])) : '') . '.');

        return [200, ['answer' => $result['answer'], 'model' => $result['model'], 'at' => gmdate('c'), 'took' => $took]
            + ($saving ? ['saved' => $this->save($race, trim((string) $body['question']), $result, $took)] : [])];
    }

    /** The feed's id of a race (a UUID); null = it is none. */
    private static function raceId(mixed $id): ?string
    {
        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? strtolower($id) : null;
    }

    /**
     * The runners of a race that the AI can give its picks for, name by number. Empty = it can no longer be bet on, so its result may
     * be known; it has too few runners for tickets; or the feed does not answer.
     */
    private static function openRunners(string $id): array
    {
        try {
            $race = (new RacingFeeds())->ladbrokesRace($id)['race'];
        } catch (Throwable) {
            return [];
        }
        $runners = array_column(array_filter($race['runners'], static fn ($r) => empty($r['scratched'])), 'name', 'number');

        return strcasecmp($race['status'], 'Open') === 0 && count($runners) >= ExoticChances::MIN_RUNNERS ? $runners : [];
    }

    /**
     * @return array{by: ?string, picks: ?list<int>, dangers?: list<int>, roughies?: list<int>}|null who asked, and the AI's own top 3 with its
     *     dangers and roughies; null = it could not be saved: the page still shows the answer
     */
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
            ] + array_map(json_encode(...), $result['picks'] ?? []));

            return ['by' => session()->get('name')] + ($result['picks'] ?? ['picks' => null]);
        } catch (Throwable $e) {
            log_message('error', 'AI chat: an answer about race {race} was not saved: {msg}', ['race' => $race, 'msg' => $e->getMessage()]);

            return null;
        }
    }

    /** Where the reply to a question is kept: for the user who asked only. Null = the browser gave it no usable name. */
    private static function replyKey(mixed $id): ?string
    {
        return is_string($id) && preg_match('/^[a-z0-9]{10,40}$/', $id) ? 'chat_reply_' . session()->get('user_id') . "_{$id}" : null;
    }

    /** A kept reply stays on disk after its hour, unless it is asked for again. */
    private static function forgetOldReplies(): void
    {
        foreach ((array) cache()->getCacheInfo() as $name => $file) {
            if (str_starts_with((string) $name, 'chat_reply_') && ($file['date'] ?? time()) < time() - self::KEPT) {
                cache()->delete($name);
            }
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
