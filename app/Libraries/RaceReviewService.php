<?php

namespace App\Libraries;

use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * Post-race review of a saved AI analysis (feature key: race_review).
 *
 * Available once the race has a result and the user has a saved analysis for it. The model gets
 * the pre-race data (as the analysis saw it), the saved analysis, and the official result, and
 * explains what went right, why tips missed, and what to change. The review is stored on the
 * saved analysis row (race_analyses.review) for future reference.
 *
 * Hit / miss is worked out here, the same way as the Analysis page (AnalysisStats): a HIT when
 * the winner is one of the runners the analysis named (picks, value, roughie).
 */
class RaceReviewService
{
    public const FEATURE = 'race_review';

    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "summary": "2-4 sentences: how the analysis performed and the main reason",
          "went_right": ["what the analysis got right"],
          "went_wrong": ["where the analysis went wrong"],
          "winner_missed": "why the winner won, which pre-race signals pointed to it, and why the analysis did or did not rate it (empty if the top pick won)",
          "tips": [{"number": 0, "name": "", "verdict": "right|wrong|unlucky", "comment": "did the reasoning hold up"}],
          "luck": "events that could not be known before the race, if any (empty if none)",
          "recommendations": ["concrete changes for analysing races like this next time"],
          "lessons": ["short reusable rules learnt, e.g. \"Wet tracks: weight recent wet form above dry form\""]
        }
        Rules: one "tips" entry per tipped runner, using runner numbers exactly as given. 2-5 recommendations, 1-4 lessons.
        TXT;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?RacingFeeds $feeds = null,
        private ?RaceAnalysisModel $analyses = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->feeds    ??= new RacingFeeds();
        $this->analyses ??= new RaceAnalysisModel();
    }

    /** Why the Review button cannot be used right now, or null when it can. */
    public static function unavailableReason(): ?string
    {
        return match (true) {
            ! (new AiFeatureService())->settings(self::FEATURE)['enabled'] => 'The AI analysis review is switched off. An admin can turn it on under System → AI.',
            ! service('openRouterKey')->exists()                           => 'AI is not set up yet: an admin needs to save an OpenRouter API key under System → AI.',
            service('aiSettings')->modelFor(self::FEATURE) === null        => 'AI is not set up yet: an admin needs to choose a model under System → AI.',
            default                                                       => null,
        };
    }

    /**
     * Reviews the user's saved analysis of a race that has run, and saves the review.
     *
     * @return array{review: array, model: string, tokens: int, cost: ?float, reviewedAt: string, race: string}
     */
    public function review(string $userId, string $source, string $raceId): array
    {
        if (($reason = self::unavailableReason()) !== null) {
            throw new InvalidArgumentException($reason);
        }

        if (! in_array($source, ['ladbrokes', 'pmu'], true) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raceId)) {
            throw new InvalidArgumentException('Unknown race.');
        }

        $row = $this->analyses->findFor($userId, $source, $raceId);
        if ($row === null) {
            throw new InvalidArgumentException('Save an AI analysis for this race first: only saved analyses can be reviewed.');
        }

        $race = ($source === 'ladbrokes'
            ? $this->feeds->ladbrokesRace($raceId)
            : $this->feeds->pmuRace($row['race_date'], $raceId))['race'] ?? null;

        if (! is_array($race) || empty($race['resulted'])) {
            throw new InvalidArgumentException('The race has no result yet. The review is available once results are in.');
        }

        $analysis = json_decode($row['analysis'], true) ?: [];
        $result   = $this->result($race);
        $verdict  = $this->verdict($analysis, $result);

        $reply = $this->ai->chat(self::FEATURE, [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n" . self::OUTPUT_FORMAT],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => "Race data before the race:\n" . $this->json((new RaceAnalysisService())->raceContext($race))],
                ['type' => 'text', 'text' => "The pre-race analysis ({$row['model']}):\n" . $this->json($analysis)],
                ['type' => 'text', 'text' => "Official result:\n" . $this->json($result)
                    . "\n\nScored as: " . strtoupper($verdict['verdict']) . ($verdict['caughtBy'] ? " (winner was tipped as {$verdict['caughtBy']})" : ' (winner was not tipped)') . '.'],
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => 'Review the analysis against the result in the JSON format described.'],
            ]],
        ], $this->options());

        $review = $this->clean($this->decode($reply), $analysis) + $verdict + ['winner' => $result['finish'][0] ?? null];
        $out    = [
            'review' => $review,
            'model'  => $reply['model'],
            'tokens' => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'   => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
        ];

        $this->analyses->saveReview($row['id'], $out);

        return $out + ['reviewedAt' => date('c'), 'race' => (string) $row['race_title']];
    }

    /** Finishing order (placed runners first), margins, starting odds and dividends. */
    private function result(array $race): array
    {
        $finish = [];

        foreach ($race['runners'] ?? [] as $r) {
            if (! empty($r['position'])) {
                $finish[] = array_filter([
                    'position' => (int) $r['position'],
                    'number'   => isset($r['number']) ? (string) $r['number'] : null,
                    'name'     => $r['name'] ?? '',
                    'odds'     => $r['odds'] ?? null,
                    'note'     => $r['note'] ?? '',
                ], static fn ($v) => $v !== null && $v !== '');
            }
        }

        usort($finish, static fn ($a, $b) => $a['position'] <=> $b['position']);

        return array_filter([
            'finish'    => $finish,
            'scratched' => array_values(array_map(static fn ($r) => '#' . ($r['number'] ?? '?') . ' ' . ($r['name'] ?? ''),
                array_filter($race['runners'] ?? [], static fn ($r) => ! empty($r['scratched'])))),
            'dividends' => $race['dividends'] ?? [],
        ]);
    }

    /**
     * HIT when the winner was named by the analysis (same rule as AnalysisStats), plus the
     * finishing position of every tipped runner and whether the decision model's likely hit won.
     */
    public function verdict(array $analysis, array $result): array
    {
        $winner = (string) ($result['finish'][0]['number'] ?? '');
        $places = array_column($result['finish'] ?? [], 'position', 'number');
        $roles  = [];

        foreach ($analysis['picks'] ?? [] as $i => $p) {
            $roles[] = [(string) ($p['number'] ?? ''), 'pick ' . ($i + 1)];
        }
        foreach (['value', 'roughie'] as $role) {
            if (! empty($analysis[$role]['number'])) {
                $roles[] = [(string) $analysis[$role]['number'], $role];
            }
        }

        $caughtBy = null;
        $tipped   = [];
        foreach ($roles as [$number, $role]) {
            $tipped[$number] = $places[$number] ?? null;
            $caughtBy      ??= $number === $winner && $winner !== '' ? $role : null;
        }

        $likely = (string) ($analysis['decision']['likely'] ?? '');

        return [
            'verdict'   => $caughtBy !== null ? 'hit' : 'miss',
            'caughtBy'  => $caughtBy,
            'topWon'    => $caughtBy === 'pick 1',
            'positions' => $tipped,                                          // tipped runner number => finishing position (null = unplaced)
            'likelyWon' => $likely !== '' ? $likely === $winner : null,      // null = no decision model verdict
        ];
    }

    private function options(): array
    {
        $config  = config('Ai');
        $options = ['temperature' => 0.3, 'max_tokens' => $config->raceReviewMaxTokens];

        if (in_array($config->raceAnalysisReasoning, ['low', 'medium', 'high'], true)) {
            $options['reasoning'] = ['effort' => $config->raceAnalysisReasoning];
        }

        return $options;
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /** LLMs sometimes wrap JSON in prose or fences: take the first { to the last }. */
    private function decode(array $reply): array
    {
        $content = $reply['content'];
        $start   = strpos($content, '{');
        $end     = strrpos($content, '}');
        $data    = ($start !== false && $end > $start) ? json_decode(substr($content, $start, $end - $start + 1), true) : null;

        if (! is_array($data)) {
            log_message('error', 'AI race review: unreadable reply from {model} (finish: {finish}, {len} chars).', [
                'model' => $reply['model'], 'finish' => $reply['finish'] ?: '?', 'len' => strlen($content),
            ]);

            throw new RuntimeException($reply['finish'] === 'length'
                ? 'The AI ran out of reply space before finishing. Try again, or choose a non-reasoning model under System → AI.'
                : 'The AI reply could not be read. Try again, or choose a different model under System → AI.');
        }

        return $data;
    }

    /** Never trust the model: known keys, plain strings, tips only for runners the analysis named. */
    public function clean(array $data, array $analysis): array
    {
        $str  = static fn ($v, int $max = 800): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $list = static fn ($v, int $max) => array_values(array_filter(array_map(static fn ($s) => $str($s, 400), array_slice((array) $v, 0, $max))));

        $named = [];
        foreach ([...($analysis['picks'] ?? []), $analysis['value'] ?? null, $analysis['roughie'] ?? null] as $x) {
            if (! empty($x['number'])) {
                $named[(string) $x['number']] = (string) ($x['name'] ?? '');
            }
        }

        $tips = [];
        foreach ((array) ($data['tips'] ?? []) as $t) {
            $number = is_array($t) ? $str($t['number'] ?? '', 10) : '';
            if (isset($named[$number]) && ! isset($tips[$number])) {
                $verdict       = strtolower($str($t['verdict'] ?? '', 10));
                $tips[$number] = [
                    'number'  => $number,
                    'name'    => $named[$number],
                    'verdict' => in_array($verdict, ['right', 'wrong', 'unlucky'], true) ? $verdict : '',
                    'comment' => $str($t['comment'] ?? '', 500),
                ];
            }
        }

        $review = [
            'summary'         => $str($data['summary'] ?? '', 1200),
            'went_right'      => $list($data['went_right'] ?? [], 6),
            'went_wrong'      => $list($data['went_wrong'] ?? [], 6),
            'winner_missed'   => $str($data['winner_missed'] ?? '', 1200),
            'tips'            => array_values($tips),
            'luck'            => $str($data['luck'] ?? '', 600),
            'recommendations' => $list($data['recommendations'] ?? [], 6),
            'lessons'         => $list($data['lessons'] ?? [], 5),
        ];

        if ($review['summary'] === '' && $review['recommendations'] === []) {
            throw new RuntimeException('The AI review came back empty. Try again.');
        }

        return $review;
    }
}
