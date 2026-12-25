<?php

namespace App\Libraries;

use App\Models\RaceAnalysisModel;
use App\Models\RaceProfileModel;
use InvalidArgumentException;
use Throwable;

/**
 * The racing data the AI chat can read, offered to the model as tools (function calling).
 * Read-only, racing data only: the user's own saved analyses (with results and reviews), their performance stats,
 * the racing feed (meetings, race cards, results) and the racing guidelines learnt from reviews.
 * Users, the audit log and settings are never offered.
 */
class ChatTools
{
    /** Longest tool result passed back to the model. */
    public const MAX_RESULT = 40000;

    private const TYPES = ['thoroughbred' => 'T', 'greyhound' => 'G', 'harness' => 'H'];

    public function __construct(
        private string $userId,
        private ?RaceAnalysisModel $analyses = null,
        private ?RacingFeeds $feeds = null,
    ) {
        $this->analyses ??= new RaceAnalysisModel();
        $this->feeds    ??= new RacingFeeds();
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
            $tool('search_saved_analyses', 'Search the user\'s saved AI race analyses, newest race first. Each result has its id, race, '
                . 'type, kind (a race can have three: with odds, without odds, and the merger of both), model, status, hit/miss score, pick 1 and winner. Use get_saved_analysis with an id for the full detail.', [
                    'query'     => ['type' => 'string', 'description' => 'Words in the race name or meeting, e.g. "Flemington"'],
                    'from'      => $date + ['description' => 'Earliest race date, YYYY-MM-DD'],
                    'to'        => $date + ['description' => 'Latest race date, YYYY-MM-DD'],
                    'race_type' => $type,
                    'status'    => ['type' => 'string', 'enum' => ['any', 'upcoming', 'resulted', 'reviewed']],
                    'result'    => ['type' => 'string', 'enum' => ['any', 'hit', 'miss']],
                    'model'     => ['type' => 'string', 'description' => 'AI model id that made the analysis'],
                    'limit'     => ['type' => 'integer', 'description' => 'At most 40, default 20'],
                ]),
            $tool('get_saved_analysis', 'One saved analysis in full: the race, the market when analysed, the analysis and tips, the result '
                . 'with every runner\'s form, the hit score and the post-race review. A race not run yet also gets its current race card.', [
                    'id' => ['type' => 'string', 'description' => 'The saved analysis id (26 characters) from search_saved_analyses'],
                ], ['id']),
            $tool('get_performance_stats', 'How the user\'s saved analyses performed (the Analysis page figures; a race counts once per kind of analysis): races, hits, hit rate, '
                . 'which tip named the winner, where each tip finished, by model and race type, and winner profiles.', [
                    'from'      => $date,
                    'to'        => $date,
                    'race_type' => $type,
                    'model'     => ['type' => 'string'],
                ]),
            $tool('list_meetings', 'Race meetings on a date from the racing feed, with each race\'s id, number, name, start time (UTC), '
                . 'distance and status. Use get_race_card with a race id for runners and results.', [
                    'date'      => $date + ['description' => 'YYYY-MM-DD, default today'],
                    'race_type' => $type,
                    'meeting'   => ['type' => 'string', 'description' => 'Only meetings whose name contains this'],
                ], ['race_type']),
            $tool('get_race_card', 'A race from the racing feed: track, conditions, every runner (form, barrier, weight, jockey/driver, '
                . 'trainer, odds, market chance) and the result and dividends once it has run. Says if the user has a saved analysis of it.', [
                    'race_id' => ['type' => 'string', 'description' => 'Race id from list_meetings (a UUID)'],
                ], ['race_id']),
            $tool('get_winner_profiles', 'What past winners had in common, from the race and winner profiles made by post-race reviews '
                . '(every user\'s reviewed races, each race once): the most common winning types (market standing · run style · recent form) '
                . 'with example winners, the winning types per course, the winner\'s market rank, barrier (inside/middle/wide), run style, '
                . 'pace of the race, median winning price and how often winners had each trait (favourite, firmed, led, won last start, '
                . 'top prize money, fastest time, AI rated it 1st...). Narrow it by course, distance and track.', [
                    'race_type'  => $type,
                    'distance_m' => ['type' => 'integer', 'description' => 'Race distance in metres: compares races in the same distance band'],
                    'track'      => ['type' => 'string', 'description' => 'Track condition word, e.g. good, soft, heavy'],
                    'course'     => ['type' => 'string', 'description' => 'Meeting / course name exactly as in the race data, e.g. "Ballarat"'],
                ], ['race_type']),
            $tool('get_guidelines', 'The racing guidelines the system learnt from post-race reviews (added to every race analysis), '
                . 'accuracy by guideline version and the mistakes reviews tagged most often.'),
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
                'search_saved_analyses' => $this->search($args),
                'get_saved_analysis'    => $this->savedAnalysis($args),
                'get_performance_stats' => $this->stats($args),
                'list_meetings'         => $this->meetings($args),
                'get_race_card'         => $this->raceCard($args),
                'get_winner_profiles'   => $this->winnerProfiles($args),
                'get_guidelines'        => $this->guidelines(),
                default                 => throw new InvalidArgumentException("Unknown tool {$name}."),
            };
        } catch (InvalidArgumentException $e) {
            $result = ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            log_message('error', 'Chat tool {tool} failed: {msg}', ['tool' => $name, 'msg' => $e->getMessage()]);
            $result = ['error' => 'The data could not be read: ' . mb_substr($e->getMessage(), 0, 200)];
        }

        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';

        return strlen($json) > self::MAX_RESULT
            ? mb_strcut($json, 0, self::MAX_RESULT) . '… [cut short: ask for less, e.g. a narrower date range or a lower limit]'
            : $json;
    }

    // ---------------- Tools ----------------

    private function search(array $a): array
    {
        $result = in_array($a['result'] ?? '', ['hit', 'miss'], true) ? $a['result'] : '';
        $limit  = max(1, min(40, (int) ($a['limit'] ?? 20)));
        $rows   = $this->analyses->chatSearch($this->userId, [
            'search'     => self::text($a['query'] ?? '', 60),
            'from'       => self::date($a['from'] ?? ''),
            'to'         => self::date($a['to'] ?? ''),
            'discipline' => self::TYPES[$a['race_type'] ?? ''] ?? '',
            'model'      => self::text($a['model'] ?? '', 100),
            'status'     => $result !== '' ? 'resulted' : (in_array($a['status'] ?? '', ['upcoming', 'resulted', 'reviewed'], true) ? $a['status'] : ''),
        ]);

        $out = [];
        foreach ($rows as $row) {
            $item = self::summary($row);
            if ($result !== '' && ($item['result'] ?? null) !== $result) {
                continue;
            }
            $out[] = $item;
        }

        return ['found' => count($out), 'shown' => min($limit, count($out)), 'analyses' => array_slice($out, 0, $limit)];
    }

    private function savedAnalysis(array $a): array
    {
        $id  = strtoupper(self::text($a['id'] ?? '', 26));
        $row = preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) ? $this->analyses->chatRace($this->userId, $id) : null;

        if ($row === null) {
            throw new InvalidArgumentException('No saved analysis of this user has that id. Use search_saved_analyses to find one.');
        }

        return ChatService::raceContext($row, $this->liveCard($row));
    }

    private function stats(array $a): array
    {
        $filters = [
            'from'       => self::date($a['from'] ?? ''),
            'to'         => self::date($a['to'] ?? ''),
            'source'     => '',
            'discipline' => self::TYPES[$a['race_type'] ?? ''] ?? '',
            'model'      => self::text($a['model'] ?? '', 100),
        ];

        $rows  = $this->analyses->settledFor($this->userId, $filters);
        $stats = (new AnalysisStats())->build($rows);
        $same  = (new AnalysisStats())->compare($rows, $stats['recent']);

        return self::statsContext($stats, $filters) + ['kinds_compared_on_the_same_races' => [
            'races' => $same['races'],
            'kinds' => array_map(static fn ($g) => ['hits' => $g['hits'], 'misses' => $g['misses'], 'pick1_won' => $g['topWon'],
                'average_missed_pct' => $g['missed']['races'] ? round(AnalysisStats::averageMissed($g['missed']), 1) : null], $same['groups']),
            'clear_winner' => ! empty($same['lead']['clear']) ? $same['lead']['best'] : null,
        ]];
    }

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

        $out = (new RaceAnalysisService())->raceContext($race);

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

        $saved = array_column($this->analyses->allFor($this->userId, 'ladbrokes', $id), 'id', 'variant');
        $out['saved_analysis_id']  = $saved['odds'] ?? $saved['no_odds'] ?? $saved['merger'] ?? null;
        $out['saved_analysis_ids'] = $saved; // by kind: odds, no_odds, merger

        return $out;
    }

    private function winnerProfiles(array $args): array
    {
        $disc = self::TYPES[$args['race_type'] ?? ''] ?? null;
        if ($disc === null) {
            throw new InvalidArgumentException('race_type must be thoroughbred, greyhound or harness.');
        }
        $band  = isset($args['distance_m']) && is_numeric($args['distance_m']) ? RaceProfiler::distanceBand($disc, (float) $args['distance_m']) : '';
        $track = strtolower(trim((string) ($args['track'] ?? '')));
        $scope = [
            'discipline'    => $disc,
            'distance_band' => $band,
            'track'         => preg_match('/^[a-z]{1,20}$/', $track) ? $track : '',
            'meeting'       => mb_substr(trim((string) ($args['course'] ?? '')), 0, 120),
        ];
        $model = new RaceProfileModel();
        $stats = $model->stats($scope);

        return [
            'compared'     => $scope,
            'races'        => $stats['races'],
            'by_course'    => $scope['meeting'] === '' ? array_slice($model->breakdown($scope, 'meeting'), 0, 15) : null,
            'note'         => $stats['races'] < RaceProfileModel::MIN_RACES ? 'Too few reviewed races to draw conclusions.' : null,
            'trait_labels' => RaceProfiler::TRAITS,
            'edges_note'   => 'stats.edges and stats.type_edges compare winners with the whole field: wins = winners with it, expected = '
                . 'winners chance alone would give (every runner equally likely), lift = wins / expected (above 1 = won more often than chance).',
            'stats'        => $stats,
        ];
    }

    private function guidelines(): array
    {
        $insights = new ReviewInsightsService();
        $current  = $insights->current();
        $live     = $insights->liveReport();

        return [
            'current_version' => $current === null ? null : [
                'id'           => $current['id'],
                'created_at'   => $current['created_at'] ?? null,
                'from_reviews' => $current['review_count'] ?? null,
                'summary'      => $current['summary'] ?? null,
                'guidelines'   => array_map(static fn ($g) => array_filter([
                    'text'       => $g['text'] ?? null,
                    'applies_to' => $g['applies_to'] ?? null,
                    'distance'   => $g['distance'] ?? null,
                    'support'   => $g['support'] ?? null,
                    'tag'        => $g['tag'] ?? null,
                    'direction'  => $g['direction'] ?? null,
                ], static fn ($v) => $v !== null && $v !== ''), $current['list']),
            ],
            'accuracy_by_version' => $live['versions'] ?? [],
            'mistakes_tagged'     => $live['errors'] ?? [],
        ];
    }

    // ---------------- Helpers ----------------

    /** The current race card for a saved analysis whose race has not been settled yet, or null. */
    public function liveCard(array $row): ?array
    {
        if (! empty($row['settled_at']) || ($row['source'] ?? '') !== 'ladbrokes' || empty($row['race_id'])) {
            return null;
        }

        try {
            $race = $this->feeds->ladbrokesRace((string) $row['race_id'])['race'] ?? null;

            return is_array($race) && is_array($race['runners'] ?? null) ? (new RaceAnalysisService())->raceContext($race) : null;
        } catch (Throwable $e) {
            log_message('warning', 'Chat: race card not loaded: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }
    }

    /** One saved analysis as a search result line. */
    public static function summary(array $row): array
    {
        $analysis = json_decode((string) ($row['analysis'] ?? ''), true) ?: [];
        $outcome  = json_decode((string) ($row['outcome'] ?? ''), true) ?: [];
        $pick1    = $analysis['picks'][0] ?? null;
        $item     = [
            'id'     => $row['id'],
            'race'   => ChatService::raceLabel($row),
            'type'   => AnalysisStats::DISCIPLINES[$row['discipline'] ?? ''] ?? 'Unknown',
            'kind'   => RaceAnalysisModel::VARIANTS[$row['variant'] ?? RaceAnalysisModel::variantOf($analysis)] ?? null,
            'model'  => $row['model'] ?? null,
            'status' => $row['reviewed_at'] ? 'reviewed' : ($row['settled_at'] ? 'resulted' : 'upcoming'),
            'odds_when_analysed' => RaceAnalysisService::madeWithoutOdds($analysis) ? 'none: tips are the AI\'s own estimate' : null,
            'pick1'  => is_array($pick1) ? trim('#' . ($pick1['number'] ?? '?') . ' ' . ($pick1['name'] ?? '')) : null,
        ];

        if (($outcome['status'] ?? '') === 'resulted') {
            $positions = [];
            $winner    = null;
            foreach ((array) ($outcome['runners'] ?? []) as $r) {
                if (! is_array($r) || ! isset($r['n'])) {
                    continue;
                }
                $pos = empty($r['scr']) ? ($r['pos'] ?? null) : null;
                $positions[(string) $r['n']] = $pos;
                if ($pos === 1) {
                    $winner = '#' . $r['n'] . ' ' . ($r['nm'] ?? '') . (isset($r['odd']) ? ' @' . $r['odd'] : '');
                }
            }
            $score          = HitRule::score(HitRule::picks($analysis), $positions);
            $item['result'] = $score['hit'] ? 'hit' : 'miss';
            $item['score']  = HitRule::short($score);
            $item['missed_pct'] = HitRule::missed(HitRule::tips($analysis), $positions);
            $item['hit_pct']    = HitRule::hitPct($item['missed_pct']);
            $item['bets_won'] = HitRule::bets(HitRule::exotics(HitRule::picks($analysis), $positions)) ?: null;
            $item['winner'] = $winner;
        } elseif (! empty($row['settled_at'])) {
            $item['status'] = (string) ($outcome['status'] ?? '') ?: 'no result';
        }

        return array_filter($item, static fn ($v) => $v !== null);
    }

    /** The Analysis page figures, trimmed for the model; with $maxRaces > 0 also the newest races. */
    public static function statsContext(array $stats, array $filters, int $maxRaces = 0): array
    {
        $rate   = static fn (int $part, int $total) => $total > 0 ? round(100 * $part / $total, 1) : null;
        $missed = static fn (array $m) => $m['races'] > 0 ? round(AnalysisStats::averageMissed($m), 1) : null;
        $groups = static function (array $rows) use ($rate, $missed): array {
            $out = [];
            foreach ($rows as $key => $g) {
                $out[$key] = ['races' => $g['races'], 'hits' => $g['hits'], 'hit_rate' => $rate($g['hits'], $g['races']), 'pick1_won' => $g['topWon'],
                    'average_hit_pct' => HitRule::hitPct($missed($g['missed'])), 'average_missed_pct' => $missed($g['missed']),
                    'quinella_hits' => $g['exotics']['quinella'], 'trifecta_hits' => $g['exotics']['trifecta'], 'trifecta_hits_any_order' => $g['exotics']['trifectaBox']];
            }

            return $out;
        };
        $types  = array_map(static fn ($d) => AnalysisStats::DISCIPLINES[$d] ?? 'Unknown', array_keys($stats['byDiscipline']));
        $roles  = static fn (array $keys) => array_map(static fn ($k) => AnalysisStats::ROLES[$k] ?? $k, $keys);

        $out = [
            'filters'  => array_filter($filters),
            'hit_rule' => 'HIT = the winner was pick 1 or pick 2; otherwise a MISS. Lower picks, value and roughie do not count. '
                . 'Missed % = how far all the tips (picks, value and roughie) failed to fill the first four places (first three with 3 tips), any order; 100% when none finished there; hit % = the rest of the 100%, not the same as hit_rate (share of races that were a HIT); the average covers hits and misses. '
                . 'Quinella hit = picks 1 and 2 ran first and second in any order; trifecta hit = picks 1, 2 and 3 ran 1st, 2nd and 3rd in that order.',
            'summary'  => [
                'races'            => $stats['races'],
                'hits'             => $stats['hits'],
                'misses'           => $stats['misses'],
                'hit_rate'         => $rate($stats['hits'], $stats['races']),
                'hits_to_misses'   => HitRule::ratio($stats['hits'], $stats['misses']),
                'average_hit_pct'    => HitRule::hitPct($missed($stats['missed'])),
                'average_missed_pct' => $missed($stats['missed']),
                'pick1_won'        => $stats['topWon'],
                'quinella_hits'    => $stats['exotics']['quinella'],    // picks 1 and 2 ran first and second, any order
                'trifecta_hits'    => $stats['exotics']['trifecta'],    // picks 1, 2, 3 ran 1st, 2nd, 3rd in that order
                'trifecta_hits_any_order' => $stats['exotics']['trifectaBox'],
                'winner_named'     => $stats['named'],
                'winner_not_named' => $stats['notNamed'],
                'excluded_abandoned'   => $stats['abandoned'],
                'excluded_unavailable' => $stats['unavailable'],
            ],
            'winner_named_by'          => array_combine($roles(array_keys($stats['caughtBy'])), $stats['caughtBy']),
            'where_each_call_finished' => array_combine(
                $roles(array_keys($stats['tally'])),
                array_map(static fn ($t) => array_combine(array_map(static fn ($b) => AnalysisStats::BUCKETS[$b], array_keys($t)), $t), $stats['tally']),
            ),
            'by_model'        => $groups($stats['byModel']),
            'by_race_type'    => array_combine($types, array_values($groups($stats['byDiscipline']))),
            'by_odds_when_analysed' => array_combine(
                array_map(static fn ($k) => AnalysisStats::ODDS[$k], array_keys($stats['byOdds'])), array_values($groups($stats['byOdds']))),
            'winner_profiles' => [
                'note' => 'Averages over winners the AI named ("named") and winners it did not name ("not_named"), by race type.',
                'data' => array_combine(
                    array_map(static fn ($k) => $k === 'all' ? 'All' : (AnalysisStats::DISCIPLINES[$k] ?? 'Unknown'), array_keys($stats['profiles'])),
                    array_map(static fn ($p) => ['named' => $p['hit'], 'not_named' => $p['miss']], $stats['profiles']),
                ),
            ],
        ];

        if ($maxRaces > 0) {
            $out['races'] = array_map(static fn (array $r) => [
                'id'     => $r['id'] ?? null,
                'date'   => $r['date'],
                'race'   => trim(($r['meeting'] ? $r['meeting'] . ' · ' : '') . $r['race']),
                'result' => lcfirst(HitRule::label($r['hit'], $r['missed'])) . ' (' . implode(', ', [HitRule::short($r['score']), ...HitRule::bets($r['exotics'])]) . ')',
                'winner' => '#' . $r['winner']['number'] . ' ' . $r['winner']['name'],
                'named_as' => $r['caughtBy'] !== null ? (AnalysisStats::ROLES[$r['caughtBy']] ?? $r['caughtBy']) : null,
                'model'  => $r['model'],
            ], array_slice($stats['recent'], 0, $maxRaces));
        }

        return $out;
    }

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
