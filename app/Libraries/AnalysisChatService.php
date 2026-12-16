<?php

namespace App\Libraries;

use InvalidArgumentException;

/**
 * Analysis chat (feature key: analysis_chat): answers questions about the Analysis page.
 * The page's figures (AnalysisStats::build for the chosen filters) are sent as JSON with each question,
 * together with the last few messages of the conversation. Nothing is stored: the browser keeps the history.
 */
class AnalysisChatService
{
    public const FEATURE = 'analysis_chat';

    /** Longest question accepted, and longest earlier message passed back to the model. */
    public const MAX_QUESTION = 1000;

    public const MAX_MESSAGE = 4000;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?RacingFeeds $feeds = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->feeds    ??= new RacingFeeds();
    }

    public static function unavailableReason(): ?string
    {
        return match (true) {
            ! (new AiFeatureService())->settings(self::FEATURE)['enabled'] => 'The analysis chat is switched off. An admin can turn it on under System → AI.',
            ! service('openRouterKey')->exists()                           => 'AI is not set up yet: an admin needs to save an OpenRouter API key under System → AI.',
            service('aiSettings')->modelFor(self::FEATURE) === null        => 'AI is not set up yet: an admin needs to choose a model under System → AI.',
            default                                                       => null,
        };
    }

    /**
     * @param array $stats    AnalysisStats::build output
     * @param array $filters  the page's filters
     * @param array $history  earlier messages, oldest first: [['role' => 'user'|'assistant', 'content' => string, 'race' => ?string], ...]
     * @param array|null $race a race_analyses row the user tagged for this question (optional)
     *
     * @return array{answer: string, model: string, tokens: int, cost: ?float}
     */
    public function ask(array $stats, array $filters, array $history, string $question, ?array $race = null): array
    {
        $question = trim($question);

        if ($question === '') {
            throw new InvalidArgumentException('Type a question first.');
        }
        if (mb_strlen($question) > self::MAX_QUESTION) {
            throw new InvalidArgumentException('That question is too long. Keep it under ' . self::MAX_QUESTION . ' characters.');
        }
        if (($reason = self::unavailableReason()) !== null) {
            throw new InvalidArgumentException($reason);
        }

        $config   = config('Ai');
        $messages = [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt']
                . "\n\nToday is " . date('Y-m-d') . ".\nThe Analysis page data:\n"
                . json_encode(self::context($stats, $filters, $config->analysisChatMaxRaces), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            ...($race !== null ? [['role' => 'system', 'content' => 'The user tagged this race with a saved AI analysis for the next question. '
                . "Answer about it from this data (and compare it with the page data when that helps):\n"
                . json_encode(self::raceContext($race, $this->raceCard($race)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]] : []),
            ...self::history($history, $config->analysisChatHistory),
            ['role' => 'user', 'content' => self::tagged($question, $race !== null ? self::raceLabel($race) : null)],
        ];

        $reply  = $this->ai->chat(self::FEATURE, $messages, ['temperature' => 0.2, 'max_tokens' => $config->analysisChatMaxTokens]);
        $answer = trim($reply['content']);

        if ($answer === '') {
            throw new InvalidArgumentException($reply['finish'] === 'length'
                ? 'The model ran out of room before answering. Try a narrower question.'
                : 'The model sent an empty answer. Try again.');
        }

        return [
            'answer' => $answer,
            'model'  => $reply['model'],
            'tokens' => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'   => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
        ];
    }

    /**
     * The page's data, trimmed for the model: the summary, breakdowns, winner profiles, and the newest races.
     */
    public static function context(array $stats, array $filters, int $maxRaces): array
    {
        $rate = static fn (int $part, int $total) => $total > 0 ? round(100 * $part / $total, 1) : null;

        $groups = static function (array $rows) use ($rate): array {
            $out = [];
            foreach ($rows as $key => $g) {
                $out[$key] = [
                    'races'       => $g['races'],
                    'hits'        => $g['hits'],
                    'hit_rate'    => $rate($g['hits'], $g['races']),
                    'pick1_won'   => $g['topWon'],
                ];
            }

            return $out;
        };

        $races = array_map(static fn (array $r) => [
            'date'        => $r['date'],
            'race'        => trim(($r['meeting'] ? $r['meeting'] . ' · ' : '') . $r['race']),
            'type'        => AnalysisStats::DISCIPLINES[$r['discipline']] ?? 'Unknown',
            'result'      => $r['hit'] ? 'hit' : 'miss',
            'picks_in_top' => $r['score']['inTop'] . '/' . $r['score']['places'],
            'winner'      => '#' . $r['winner']['number'] . ' ' . $r['winner']['name'] . ($r['winner']['odds'] !== null ? ' @' . $r['winner']['odds'] : ''),
            'winner_named_as' => $r['caughtBy'] !== null ? (AnalysisStats::ROLES[$r['caughtBy']] ?? $r['caughtBy']) : null,
            'pick1'       => $r['top'] ? '#' . $r['top']['number'] . ' ' . $r['top']['name'] : null,
            'pick1_finished' => $r['topPos'] !== null ? (AnalysisStats::BUCKETS[$r['topPos']] ?? null) : null,
            'model'       => $r['model'],
        ], array_slice($stats['recent'], 0, max(0, $maxRaces)));

        $types = array_map(static fn ($d) => AnalysisStats::DISCIPLINES[$d] ?? $d, array_keys($stats['byDiscipline']));

        return [
            'filters' => array_filter($filters + ['discipline_name' => AnalysisStats::DISCIPLINES[$filters['discipline'] ?? ''] ?? null]),
            'summary' => [
                'races'            => $stats['races'],
                'hits'             => $stats['hits'],
                'misses'           => $stats['misses'],
                'hit_rate'         => $rate($stats['hits'], $stats['races']),
                'pick1_won'        => $stats['topWon'],
                'winner_named'     => $stats['named'],
                'winner_not_named' => $stats['notNamed'],
                'excluded_abandoned'   => $stats['abandoned'],
                'excluded_unavailable' => $stats['unavailable'],
            ],
            'winner_named_by'      => array_combine(array_map(static fn ($k) => AnalysisStats::ROLES[$k], array_keys($stats['caughtBy'])), $stats['caughtBy']),
            'where_each_call_finished' => array_combine(
                array_map(static fn ($k) => AnalysisStats::ROLES[$k], array_keys($stats['tally'])),
                array_map(static fn ($t) => array_combine(array_map(static fn ($b) => AnalysisStats::BUCKETS[$b], array_keys($t)), $t), $stats['tally']),
            ),
            'by_model'             => $groups($stats['byModel']),
            'by_race_type'         => array_combine($types, array_values($groups($stats['byDiscipline']))),
            'winner_profiles'      => [
                'note' => 'Averages over winners the AI named ("named") and winners it did not name ("not_named"), by race type.',
                'data' => array_combine(
                    array_map(static fn ($k) => $k === 'all' ? 'All' : (AnalysisStats::DISCIPLINES[$k] ?? 'Unknown'), array_keys($stats['profiles'])),
                    array_map(static fn ($p) => ['named' => $p['hit'], 'not_named' => $p['miss']], $stats['profiles']),
                ),
            ],
            'races_shown'          => count($races) . ' of ' . count($stats['recent']) . ', newest first',
            'races'                => $races,
        ];
    }

    /**
     * Earlier messages from the browser, checked: only user/assistant text, each cut short, the newest $keep.
     */
    public static function history(array $history, int $keep): array
    {
        $out = [];
        foreach ($history as $m) {
            if (! is_array($m) || ! in_array($m['role'] ?? null, ['user', 'assistant'], true) || ! is_string($m['content'] ?? null)) {
                continue;
            }
            $text = trim($m['content']);
            $race = $m['role'] === 'user' && is_string($m['race'] ?? null) ? mb_substr(trim($m['race']), 0, 200) : null;
            if ($text !== '') {
                $out[] = ['role' => $m['role'], 'content' => self::tagged(mb_substr($text, 0, self::MAX_MESSAGE), $race ?: null)];
            }
        }

        return $keep > 0 ? array_slice($out, -$keep) : [];
    }

    /** A question as the model sees it: marked with the race it was asked about, if one was tagged. */
    public static function tagged(string $question, ?string $raceLabel): string
    {
        return $raceLabel === null ? $question : "[About the tagged race: {$raceLabel}]\n{$question}";
    }

    /** How a saved analysis is named in the chat: date · meeting · race. */
    public static function raceLabel(array $row): string
    {
        return implode(' · ', array_filter([
            $row['race_date'] ?? '',
            trim((string) ($row['meeting'] ?? '')),
            trim((string) ($row['race_title'] ?? '')),
        ], static fn ($v) => $v !== ''));
    }

    /**
     * The current race card from the feed for a tagged race that has not been settled yet (the saved row has no form
     * for it), in the shape the race analysis AI reads. Null for settled races, or when the feed cannot be read.
     */
    public function raceCard(array $row): ?array
    {
        if (! empty($row['settled_at']) || ($row['source'] ?? '') !== 'ladbrokes' || empty($row['race_id'])) {
            return null;
        }

        try {
            $race = $this->feeds->ladbrokesRace((string) $row['race_id'])['race'] ?? null;

            return is_array($race) && is_array($race['runners'] ?? null) ? (new RaceAnalysisService())->raceContext($race) : null;
        } catch (\Throwable $e) {
            log_message('warning', 'Analysis chat: race card not loaded: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Everything saved about one analysed race: the race, the market when it was analysed, the analysis and tips,
     * the result with each runner's form, the hit score and the post-race review (when there is one).
     */
    public static function raceContext(array $row, ?array $raceCard = null): array
    {
        $json     = static fn ($v) => is_string($v) && $v !== '' ? (json_decode($v, true) ?: null) : null;
        $analysis = $json($row['analysis'] ?? null) ?? [];
        unset($analysis['decision']); // the tip decision model was removed: older analyses still carry its verdict
        $preRace  = $json($row['pre_race'] ?? null);
        $outcome  = $json($row['outcome'] ?? null) ?? [];
        $review   = $json($row['review'] ?? null);
        $status   = (string) ($outcome['status'] ?? '') ?: ($row['settled_at'] ? 'unavailable' : 'not run or not settled yet');

        $runners = array_values(array_filter((array) ($outcome['runners'] ?? []), 'is_array'));
        usort($runners, static fn ($a, $b) => [! empty($a['scr']), $a['pos'] ?? 99] <=> [! empty($b['scr']), $b['pos'] ?? 99]);

        $out = [
            'race' => [
                'name'        => self::raceLabel($row),
                'type'        => AnalysisStats::DISCIPLINES[$row['discipline'] ?? ''] ?? 'Unknown',
                'distance_m'  => $outcome['distance'] ?? null,
                'analysed_by' => $row['model'] ?? null,
                'analysed_at' => $row['generated_at'] ?? null,
                'minutes_to_jump_when_analysed' => $row['minutes_to_jump'] ?? null,
                'status'      => $status,
            ],
            'keys' => 'n = runner number, nm = name, pos = finishing place, scr = scratched, bar = barrier/box, odd = decimal odds, '
                . 'frm = form string (newest on the right, 0 = 10th or worse, x = spell), wt = weight, j = jockey/driver, t = trainer, '
                . 'mkt = market win chance %, prob = the analysis\'s win chance %, adj = points it moved the runner off the market.',
            'market_when_analysed' => $preRace,
            'analysis'             => $analysis,
        ];

        if ($status === 'resulted' && $runners !== []) {
            $positions = [];
            foreach ($runners as $r) {
                $positions[(string) ($r['n'] ?? '')] = empty($r['scr']) ? ($r['pos'] ?? null) : null;
            }
            $score = HitRule::score(HitRule::picks($analysis), $positions);

            $out['result'] = ['runners' => $runners];
            $out['score']  = ['verdict' => $score['hit'] ? 'hit' : 'miss', 'detail' => HitRule::describe($score)];
        } elseif ($runners !== []) {
            $out['field'] = $runners;
        }

        if ($raceCard !== null) {
            $out['race_card_now'] = $raceCard;
        } elseif ($status !== 'resulted' && $runners === []) {
            $out['race_card_now'] = 'Not available: the feed could not be read. Only the market snapshot and the analysis are known.';
        }

        if (is_array($review)) {
            $out['post_race_review'] = HitRule::rescore($review, $analysis);
        }

        return $out;
    }
}
