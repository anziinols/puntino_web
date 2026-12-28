<?php

namespace App\Libraries;

use InvalidArgumentException;
use Throwable;

/**
 * The racing data the AI chat can read, offered to the model as tools (function calling).
 * Read-only, racing data only: the racing feed (meetings, race cards, results).
 * Users, the audit log and settings are never offered.
 */
class ChatTools
{
    /** Longest tool result passed back to the model. */
    public const MAX_RESULT = 40000;

    private const TYPES = ['thoroughbred' => 'T', 'greyhound' => 'G', 'harness' => 'H'];

    public function __construct(private ?RacingFeeds $feeds = null)
    {
        $this->feeds ??= new RacingFeeds();
    }

    /** Tool definitions in the OpenAI / OpenRouter format. */
    public static function definitions(): array
    {
        $date = ['type' => 'string', 'description' => 'YYYY-MM-DD'];
        $type = ['type' => 'string', 'enum' => array_keys(self::TYPES)];
        $tool = static fn (string $name, string $description, array $properties = [], array $required = []) => [
            'type'     => 'function',
            'function' => [
                'name'        => $name,
                'description' => $description,
                'parameters'  => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required],
            ],
        ];

        return [
            $tool('list_meetings', 'Race meetings on a date from the racing feed, with each race\'s id, number, name, start time (UTC), '
                . 'distance and status. Use get_race_card with a race id for runners and results.', [
                    'date'      => $date + ['description' => 'YYYY-MM-DD, default today'],
                    'race_type' => $type,
                    'meeting'   => ['type' => 'string', 'description' => 'Only meetings whose name contains this'],
                ], ['race_type']),
            $tool('get_race_card', 'A race from the racing feed: track, conditions, every runner (form, barrier, weight, jockey/driver, '
                . 'trainer, odds, market chance) and the result and dividends once it has run.', [
                    'race_id' => ['type' => 'string', 'description' => 'Race id from list_meetings (a UUID)'],
                ], ['race_id']),
        ];
    }

    /** Runs one tool and returns its result as JSON text for the model (errors included, so the model can recover). */
    public function run(string $name, string $arguments): string
    {
        $args = json_decode($arguments !== '' ? $arguments : '{}', true);

        try {
            if (! is_array($args)) {
                throw new InvalidArgumentException('The arguments were not valid JSON.');
            }
            $result = match ($name) {
                'list_meetings' => $this->meetings($args),
                'get_race_card' => $this->raceCard($args),
                default         => throw new InvalidArgumentException("Unknown tool {$name}."),
            };
        } catch (InvalidArgumentException $e) {
            $result = ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            log_message('error', 'Chat tool {tool} failed: {msg}', ['tool' => $name, 'msg' => $e->getMessage()]);
            $result = ['error' => 'The data could not be read: ' . mb_substr($e->getMessage(), 0, 200)];
        }

        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';

        return strlen($json) > self::MAX_RESULT
            ? mb_strcut($json, 0, self::MAX_RESULT) . '… [cut short: ask for less, e.g. one meeting]'
            : $json;
    }

    // ---------------- Tools ----------------

    private function meetings(array $a): array
    {
        $type = self::TYPES[$a['race_type'] ?? ''] ?? null;
        if ($type === null) {
            throw new InvalidArgumentException('race_type is required: thoroughbred, greyhound or harness.');
        }
        $date = self::date($a['date'] ?? '') ?: date('Y-m-d');
        $name = mb_strtolower(self::text($a['meeting'] ?? '', 60));

        $meetings = [];
        foreach ($this->feeds->ladbrokesMeetings($date, $type)['meetings'] as $m) {
            if ($name !== '' && ! str_contains(mb_strtolower($m['name']), $name)) {
                continue;
            }
            $meetings[] = [
                'meeting' => $m['name'],
                'country' => $m['country'],
                'track'   => $m['track'],
                'races'   => array_map(static fn ($r) => [
                    'id' => $r['id'], 'race' => $r['number'], 'name' => $r['name'], 'start' => $r['start'], 'm' => $r['distance'], 'status' => $r['status'],
                ], $m['races']),
            ];
        }

        return ['date' => $date, 'race_type' => array_search($type, self::TYPES, true), 'meetings' => $meetings];
    }

    private function raceCard(array $a): array
    {
        $id   = self::text($a['race_id'] ?? '', 36);
        if (! preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            throw new InvalidArgumentException('race_id must be a race UUID from list_meetings.');
        }
        $race = $this->feeds->ladbrokesRace($id)['race'] ?? null;
        if (! is_array($race) || ! is_array($race['runners'] ?? null)) {
            throw new InvalidArgumentException('The feed has no race with that id.');
        }

        $out = RaceCard::context($race);

        if (! empty($race['resulted'])) {
            $finish = array_values(array_filter($race['runners'], static fn ($r) => ! empty($r['position'])));
            usort($finish, static fn ($x, $y) => $x['position'] <=> $y['position']);
            $out['status'] = 'resulted (' . ($race['status'] ?? 'final') . ')';
            $out['result'] = [
                'finish'    => array_map(static fn ($r) => array_filter([
                    'pos' => $r['position'], 'n' => $r['number'] ?? null, 'name' => $r['name'] ?? null, 'margin' => $r['note'] ?? '',
                ], static fn ($v) => $v !== null && $v !== ''), $finish),
                'dividends' => $race['dividends'] ?? [],
            ];
        }

        return $out;
    }

    // ---------------- Helpers ----------------

    private static function text($v, int $max): string
    {
        return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }

    private static function date($v): string
    {
        $v = self::text($v, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';
    }
}
