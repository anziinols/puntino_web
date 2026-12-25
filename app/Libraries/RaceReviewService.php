<?php

namespace App\Libraries;

use App\Models\RaceAnalysisModel;
use App\Models\RaceProfileModel;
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
 * Each review also profiles the race and its winner (RaceProfiler: facts from the data, plus the AI's one-line
 * "winner_profile" and "race_profile"). The facts go into the review and into race_profiles, where profiles of
 * many races are compared and shown to the AI before it analyses a similar race.
 *
 * Hit / miss is worked out here by the same rule as the Analysis page (HitRule): a HIT when the winner is
 * pick 1 or pick 2.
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
          "result_reason": {"cause": "judgement|mistake|luck", "text": "2-3 sentences: why pick 1 and pick 2 hit or missed, from the pre-jump figures"},
          "winner_missed": "why the winner won, which pre-race signals pointed to it, and why the analysis did or did not rate it (empty if the top pick won)",
          "tips": [{"number": 0, "name": "", "verdict": "right|wrong|unlucky", "comment": "did the reasoning hold up: which listed advantages and risks proved true"}],
          "references_check": [{"ref": "G1", "verdict": "helped|hurt|no_effect", "note": "one short sentence"}],
          "guideline_scores_check": [{"ref": "G1", "verdict": "right|too_high|too_low", "note": "one short sentence"}],
          "luck": "events that could not be known before the race, if any (empty if none)",
          "recommendations": ["concrete changes for analysing races like this next time"],
          "lessons": ["short reusable rules learnt, e.g. \"Wet tracks: weight recent wet form above dry form\""],
          "winner_profile": "1-2 sentences: what type of runner won (run style, market standing, form, class, barrier) and what gave it the edge",
          "race_profile": "1-2 sentences: how the race was run and what it favoured (pace, track, barrier, on-pace or off-pace runners)",
          "errors": [{"tag": "one tag from the list below", "direction": "overrated|underrated|", "runner": 0, "note": "one short sentence"}]
        }
        "winner_profile" and "race_profile" describe the type, so they can be compared across races: use the profile facts given.
        Rules: one "tips" entry per tipped runner, using runner numbers exactly as given. 2-5 recommendations, 1-4 lessons.
        "result_reason": explain a HIT as carefully as a MISS, using only what was known before the jump, with the figures from the pre-jump
        comparison given. judgement = the figures or the odds pointed to this result and the analysis read them right; mistake = they pointed
        to the winner more than to the picks, and the analysis read them wrong; luck = they did not point to the winner (or the hit), so nobody
        could have known. Most races are won by a runner that is not the favourite: a miss alone is not a mistake, and a hit alone is not
        good judgement. Never use the finish itself as the evidence.
        "references_check": one entry per item in the analysis's "references" (house guidelines G…, past-race case notes C…,
        winner profiles P), judged on this result: helped = it moved the ratings the right way, hurt = the wrong way,
        no_effect = it made no difference. Empty when the analysis cited none.
        "guideline_scores_check": one entry per guideline in the analysis's "guideline_scores" that has points: the analysis first gave each
        house guideline 0-10 points for its importance in this race ("used" = it then cited it). Were the points right, given the race data
        and how the race was run? too_high = it mattered less than that, too_low = it mattered more. Say so in "note" too when a guideline
        with 3 points or fewer was used anyway, or when "why" names something that is not in the race data. Empty when there are no scores.
        "errors": 0-4 entries, the analysis mistakes that mattered most for this result, each tagged with exactly one tag below.
        "direction": overrated = the analysis rated the runner too high on that factor, underrated = too low, empty when neither fits.
        "runner": the runner the mistake was about (0 if it was about the race as a whole). Leave "errors" empty if the analysis
        made no real mistake. Tag events nobody could know before the race "luck" and missing data "data_gap": they are not analysis errors.
        Tags:
        {tags}
        TXT;

    /** Given to the reviewer when the analysis was made without odds, where the usual market rules do not apply. */
    private const NO_ODDS_NOTE = 'This analysis was made on purpose without odds: the race had no usable ones yet, or the user chose to leave them out. Its win chances are the AI\'s own estimate, '
        . 'not an adjustment of the market, so there is no market_pct or value tip and that is not a mistake. Judge how well it read the form, '
        . 'draw and pace without prices, and do not blame it for missing what only the odds showed.';

    /** Given to the reviewer when the analysis is a merger (RaceMergerService). */
    private const MERGER_NOTE = 'This analysis is a merger of two earlier ones of the same race, one made with odds and one made without. Each runner started on '
        . 'the average of its win chances in the two ("sources" on a pick), and "adjust" is the change from that average, not from the market. Judge whether '
        . 'the merger followed the right one where they differed.';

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
     * Reviews the user's saved analysis of a race that has run, and saves the review. $variant: a RaceAnalysisModel::VARIANTS key.
     *
     * @return array{review: array, model: string, tokens: int, cost: ?float, reviewedAt: string, race: string}
     */
    public function review(string $userId, string $source, string $raceId, string $variant = 'odds'): array
    {
        if (($reason = self::unavailableReason()) !== null) {
            throw new InvalidArgumentException($reason);
        }

        if ($source !== 'ladbrokes' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raceId)) {
            throw new InvalidArgumentException('Unknown race.');
        }

        $row = $this->analyses->findFor($userId, $source, $raceId, $variant);
        if ($row === null) {
            throw new InvalidArgumentException('Save an AI analysis for this race first: only saved analyses can be reviewed.');
        }

        return $this->reviewRow($row);
    }

    /**
     * Reviews one saved analysis row (race_analyses) and saves the review: used by review() and by the automatic
     * run (spark reviews:auto), which finds the rows itself.
     *
     * @return array{review: array, model: string, tokens: int, cost: ?float, reviewedAt: string, race: string, id: string}
     */
    public function reviewRow(array $row): array
    {
        if (($reason = self::unavailableReason()) !== null) {
            throw new InvalidArgumentException($reason);
        }

        $race = $this->feeds->ladbrokesRace((string) $row['race_id'])['race'] ?? null;

        if (! is_array($race) || empty($race['resulted'])) {
            throw new InvalidArgumentException('The race has no result yet. The review is available once results are in.');
        }

        // Scratchings since the analysis are recorded in it here too, in case nobody opened the race before it ran
        $analysis = $this->analyses->recordFieldChanges($row, $race);
        $changes  = FieldChanges::reviewNote($analysis);
        unset($analysis['decision']); // the tip decision model was removed: older analyses still carry its verdict
        $result   = $this->result($race);
        $verdict  = $this->verdict($analysis, $result);

        [$before, $label] = $this->beforeRace($race, $row['pre_race'] ?? null);

        // Profiles of the race and its winner (facts from the data), for comparing races later (RaceProfileModel)
        $profile = RaceProfiler::profile($race, json_decode((string) ($row['pre_race'] ?? ''), true) ?: null, $analysis);

        // The picks beside the winner on what was known before the jump, hit or miss alike
        $preJump = self::preJump($before, $analysis, $result, $row['minutes_to_jump'] ?? null);

        $reply = $this->ai->chatJson(self::FEATURE, [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n" . self::outputFormat()],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => $label . ":\n" . $this->json((new RaceAnalysisService())->raceContext($before))],
                ['type' => 'text', 'text' => "The pre-race analysis ({$row['model']}):\n" . $this->json($analysis)],
                ...(RaceAnalysisService::madeWithoutOdds($analysis) ? [['type' => 'text', 'text' => self::NO_ODDS_NOTE]] : []),
                ...(($analysis['baseline'] ?? '') === 'merger' ? [['type' => 'text', 'text' => self::MERGER_NOTE]] : []),
                ...($changes !== '' ? [['type' => 'text', 'text' => $changes]] : []),
                ['type' => 'text', 'text' => "Official result:\n" . $this->json($result)
                    . "\n\nScored as: " . strtoupper($verdict['verdict']) . ' — ' . HitRule::describe($verdict['score'])
                    . '. A HIT needs the winner to be pick 1 or pick 2; lower picks, value and roughie do not count. '
                    . HitRule::describeMissed($verdict['missed']) . ' ' . HitRule::describeExotics($verdict['exotics']) . ' (Quinella: picks 1 and 2 first and second in any order; trifecta: picks 1, 2, 3 in that order.) '
                    . ($verdict['caughtBy'] ? "The winner was tipped as {$verdict['caughtBy']}." : 'The winner was not tipped.')
                    . "\n\nThe odds in this result are final prices. A price move after the analysis was made is not a mistake of the analysis: "
                    . 'check what it says about firming or drifting only against the prices at analysis time.'],
                ['type' => 'text', 'text' => "Profile facts worked out from the race data (race, and the winner with its traits; its prices and price moves run up to the start, after the analysis):\n" . $this->json($profile)],
                ['type' => 'text', 'text' => "Pre-jump comparison: the first two picks and the winner, on figures known before the jump:\n" . $this->json($preJump)],
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => 'Review the analysis against the result in the JSON format described.'],
            ]],
        ], $this->options());

        $review = $this->clean($this->decode($reply), $analysis) + $verdict + [
            'winner'          => $result['finish'][0] ?? null,
            'pre_jump'        => $preJump,
            'profile'         => $profile,
            'profile_compare' => RaceProfileModel::compareFor($race, (string) $row['race_id']),
        ];
        $out    = [
            'review' => $review,
            'model'  => $reply['model'],
            'tokens' => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'   => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
        ];

        $this->analyses->saveReview($row['id'], $out);

        try {
            (new RaceProfileModel())->saveFor($row, $profile);
        } catch (\Throwable $e) { // the review itself is saved: a profile that fails to save is rebuilt by spark profiles:build
            log_message('error', 'Race profile not saved for {id}: {msg}', ['id' => $row['id'], 'msg' => $e->getMessage()]);
        }

        return $out + ['reviewedAt' => date('c'), 'race' => (string) $row['race_title'], 'id' => (string) $row['id']];
    }

    /**
     * The race as the analysis saw it, and how to label it for the reviewer. The live feed now holds post-race
     * prices; reviewers given those took "no odds yet" in an analysis for a hallucination, and judged the AI's
     * adjustments against prices it never saw. So each runner's odds are put back to the pre-race snapshot
     * (race_analyses.pre_race), and a runner scratched since is shown as running, as it was then. Analyses saved before snapshots were kept say so instead.
     * The "Price moves" lines are put back too: they ran on to the final price, so an analysis that rightly said
     * "firmed" was blamed for a drift that came after it.
     *
     * @return array{0: array, 1: string}
     */
    public function beforeRace(array $race, ?string $preRace): array
    {
        $pre = json_decode((string) $preRace, true);

        if (! is_array($pre) || ! is_array($pre['runners'] ?? null)) {
            foreach ($race['runners'] as &$r) {
                $r = self::movesUntil($r, null);
            }
            unset($r);

            return [$race, 'Race data before the race (the odds shown are post-race prices: the analysis may have seen different prices, or none)'];
        }

        $odds = array_column($pre['runners'], 'odd', 'n');
        $seen = array_column($pre['runners'], null, 'n');
        foreach ($race['runners'] as &$r) {
            if (isset($seen[(string) ($r['number'] ?? '')])) {
                $r['scratched'] = ! empty($seen[(string) $r['number']]['scr']);
            }
            $r['odds'] = $odds[(string) ($r['number'] ?? '')] ?? null; // no price in the snapshot = none when analysed
            $r         = self::movesUntil($r, $r['odds']);
        }
        unset($r);

        $when = isset($pre['minutes_to_jump']) && is_numeric($pre['minutes_to_jump'])
            ? ', ' . ((int) $pre['minutes_to_jump'] >= 0 ? $pre['minutes_to_jump'] . ' min before the advertised start' : 'after the advertised start')
            : '';

        return [$race, "Race data before the race, with the odds as the analysis saw them (captured at analysis time{$when})"];
    }

    /** The runner with its "Price moves" line ending at the price the analysis saw; without that price the line goes. */
    private static function movesUntil(array $runner, mixed $odds): array
    {
        if (! isset($runner['details'])) {
            return $runner;
        }

        $details = [];
        foreach ($runner['details'] as $d) {
            if (str_starts_with((string) $d, 'Price moves:')) {
                $d = preg_match('/opened \$([\d.]+)/', (string) $d, $m) ? RacingFeeds::moveLine((float) $m[1], (float) $odds) : '';
            }
            if ($d !== '') {
                $details[] = $d;
            }
        }

        return ['details' => $details] + $runner;
    }

    /**
     * Pick 1, pick 2 and the winner as they stood before the jump: odds, the market's and the AI's win chance and the
     * measured points (MeasuredPoints).
     *
     * @param array $before beforeRace()'s race: with the odds and the field at analysis time
     *
     * @return array{minutes_to_jump: ?int, runners: list<array>}
     */
    public static function preJump(array $before, array $analysis, array $result, mixed $minutes = null): array
    {
        $field    = array_column($before['runners'] ?? [], null, 'number');
        $market   = MarketOdds::chances($before['runners'] ?? []) ?? [];
        $measured = MeasuredPoints::forField($before);
        $places   = array_column($result['finish'] ?? [], 'position', 'number');
        $picks    = array_slice(HitRule::picks($analysis), 0, HitRule::TOP);
        $chances  = array_column($analysis['picks'] ?? [], 'chance', 'number');
        $winners  = array_map('strval', array_keys($places, 1, true));

        $runners = [];
        foreach (array_unique([...array_map('strval', $picks), ...$winners]) as $n) {
            if (! isset($field[$n])) {
                continue;
            }
            $pick      = array_search($n, array_map('strval', $picks), true);
            $runners[] = array_filter([
                'number'     => $n,
                'name'       => (string) ($field[$n]['name'] ?? ''),
                'role'       => implode(', ', array_filter([$pick === false ? '' : 'pick ' . ($pick + 1), in_array($n, $winners, true) ? 'winner' : ''])),
                'finished'   => $places[$n] ?? null,
                'odds'       => MarketOdds::odds($field[$n]['odds'] ?? null),
                'market_pct' => isset($market[$n]) ? (int) round($market[$n] * 100) : null,
                'ai_pct'     => $chances[$n] ?? null,
                'advantages' => array_values($measured[$n]['advantages'] ?? []),
                'risks'      => array_values($measured[$n]['risks'] ?? []),
            ], static fn ($v) => $v !== null && $v !== '');
        }

        return ['minutes_to_jump' => is_numeric($minutes) ? (int) $minutes : null, 'runners' => $runners];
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
     * HIT by HitRule (the winner is pick 1 or pick 2, same as AnalysisStats), plus which call named
     * the winner and the finishing position of every tipped runner.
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

        $score   = HitRule::score(HitRule::picks($analysis), $places);
        $exotics = HitRule::exotics(HitRule::picks($analysis), $places);

        return [
            'verdict'   => $score['hit'] ? 'hit' : 'miss',
            'score'     => $score,    // which pick won (0 = none) and how many top picks count
            'missed'    => HitRule::missed(HitRule::tips($analysis), $places), // % of the first places the tips did not fill
            'exotics'   => $exotics,  // would the picks have won the quinella and trifecta
            'caughtBy'  => $caughtBy, // the call that named the winner, if any (not what decides a hit)
            'topWon'    => $caughtBy === 'pick 1',
            'positions' => $tipped, // tipped runner number => finishing position (null = unplaced)
        ];
    }

    /** The reply format, with the error tags from Config\Ai::$reviewErrorTags listed. */
    public static function outputFormat(): string
    {
        $tags = [];
        foreach (config('Ai')->reviewErrorTags as $tag => $meaning) {
            $tags[] = "- {$tag}: {$meaning}";
        }

        return str_replace('{tags}', implode("\n", $tags), self::OUTPUT_FORMAT);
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

    /** The JSON object of a chatJson() reply, or an error that says why there is none. */
    private function decode(array $reply): array
    {
        $content = $reply['content'];
        $data    = $reply['data'];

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

        $reason = is_array($data['result_reason'] ?? null) ? $data['result_reason'] : [];
        $cause  = strtolower($str($reason['cause'] ?? '', 12));

        $review = [
            'summary'         => $str($data['summary'] ?? '', 1200),
            'result_reason'   => ['cause' => in_array($cause, ['judgement', 'mistake', 'luck'], true) ? $cause : '', 'text' => $str($reason['text'] ?? '', 1200)],
            'went_right'      => $list($data['went_right'] ?? [], 6),
            'went_wrong'      => $list($data['went_wrong'] ?? [], 6),
            'winner_missed'   => $str($data['winner_missed'] ?? '', 1200),
            'tips'            => array_values($tips),
            'luck'            => $str($data['luck'] ?? '', 600),
            'recommendations' => $list($data['recommendations'] ?? [], 6),
            'lessons'         => $list($data['lessons'] ?? [], 5),
            'winner_profile'  => $str($data['winner_profile'] ?? '', 600),
            'race_profile'    => $str($data['race_profile'] ?? '', 600),
            'errors'          => $this->errors($data['errors'] ?? []),
            'references_check' => self::referencesCheck($data['references_check'] ?? [], $analysis),
            'guideline_scores_check' => self::scoresCheck($data['guideline_scores_check'] ?? [], $analysis),
        ];

        if ($review['summary'] === '' && $review['recommendations'] === []) {
            throw new RuntimeException('The AI review came back empty. Try again.');
        }

        return $review;
    }

    /**
     * The reviewer's verdict on the importance points the analysis gave each guideline; only ones that were scored.
     *
     * @return list<array{ref: string, text: string, points: int, verdict: string, note: string}>
     */
    public static function scoresCheck(mixed $data, array $analysis): array
    {
        $scored = array_column(array_filter((array) ($analysis['guideline_scores'] ?? []), static fn ($g) => is_array($g) && isset($g['ref'], $g['points'])), null, 'ref');
        $out    = [];
        foreach ((array) $data as $c) {
            $ref     = is_array($c) && is_scalar($c['ref'] ?? null) ? strtoupper(trim((string) $c['ref'])) : '';
            $verdict = is_array($c) && is_scalar($c['verdict'] ?? null) ? strtolower(trim((string) $c['verdict'])) : '';
            if (isset($scored[$ref]) && ! isset($out[$ref]) && in_array($verdict, ['right', 'too_high', 'too_low'], true)) {
                $out[$ref] = ['ref' => $ref, 'text' => (string) $scored[$ref]['text'], 'points' => (int) $scored[$ref]['points'], 'verdict' => $verdict,
                    'note' => mb_substr(trim(is_scalar($c['note'] ?? null) ? (string) $c['note'] : ''), 0, 300)];
            }
        }

        return array_values($out);
    }

    /**
     * The reviewer's verdict on each reference the analysis cited: only refs the analysis lists, one each, with the
     * reference's text copied in so it stays readable after the guidelines change.
     *
     * @return list<array{ref: string, kind: string, text: string, verdict: string, note: string}>
     */
    public static function referencesCheck(mixed $data, array $analysis): array
    {
        $cited = [];
        foreach ((array) ($analysis['references'] ?? []) as $r) {
            if (is_array($r) && isset($r['ref'])) {
                $cited[(string) $r['ref']] = $r;
            }
        }

        $out = [];
        foreach ((array) $data as $c) {
            $ref = is_array($c) && is_scalar($c['ref'] ?? null) ? strtoupper(trim((string) $c['ref'])) : '';
            if (! isset($cited[$ref]) || isset($out[$ref])) {
                continue;
            }
            $verdict   = strtolower(trim(is_scalar($c['verdict'] ?? null) ? (string) $c['verdict'] : ''));
            $out[$ref] = [
                'ref'     => $ref,
                'kind'    => (string) ($cited[$ref]['kind'] ?? ''),
                'text'    => (string) ($cited[$ref]['text'] ?? ''),
                'verdict' => in_array($verdict, ['helped', 'hurt', 'no_effect'], true) ? $verdict : '',
                'note'    => mb_substr(trim(is_scalar($c['note'] ?? null) ? (string) $c['note'] : ''), 0, 300),
            ];
        }

        return array_values($out);
    }

    /**
     * Error tags: known tags only (Config\Ai::$reviewErrorTags), one entry per tag and runner, at most 4.
     *
     * @return list<array{tag: string, direction: string, runner: string, note: string}>
     */
    private function errors(mixed $list): array
    {
        $known = config('Ai')->reviewErrorTags;
        $out   = [];

        foreach (array_slice(is_array($list) ? $list : [], 0, 8) as $e) {
            $tag = is_array($e) && is_scalar($e['tag'] ?? null) ? strtolower(trim((string) $e['tag'])) : '';
            if (! isset($known[$tag])) {
                continue;
            }

            $direction = strtolower(trim(is_scalar($e['direction'] ?? null) ? (string) $e['direction'] : ''));
            $runner    = trim(is_scalar($e['runner'] ?? null) ? (string) $e['runner'] : '');
            $runner    = preg_match('/^[A-Za-z0-9]{1,10}$/', $runner) && $runner !== '0' ? $runner : '';
            $key       = $tag . '|' . $runner;

            if (! isset($out[$key])) {
                $out[$key] = [
                    'tag'       => $tag,
                    'direction' => in_array($direction, ['overrated', 'underrated'], true) ? $direction : '',
                    'runner'    => $runner,
                    'note'      => mb_substr(trim(is_scalar($e['note'] ?? null) ? (string) $e['note'] : ''), 0, 300),
                ];
            }

            if (count($out) >= 4) {
                break;
            }
        }

        return array_values($out);
    }
}
