<?php

namespace App\Libraries;

use App\Models\RaceFactModel;
use App\Models\RaceProfileModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * AI race analysis for the form guide (feature key: race_analysis).
 *
 * The race is fetched server-side from the same feed the form guide shows, so the
 * model sees exactly what is on the page and the browser cannot inject data.
 * Results are hidden from the model so a finished race is analysed as pre-race.
 * The reply is a fixed JSON shape; it is validated against the field before display.
 */
class RaceAnalysisService
{
    public const FEATURE = 'race_analysis';

    private const CACHE_TTL = 600; // 10 minutes: same race, prompt, files and model → same answer

    /**
     * Appended to the admin's prompt so the page can always render the reply. {max} is Config\Ai::$raceAnalysisMaxAdjust.
     *
     * The market is the baseline: the model rates runners as an adjustment to their odds-implied chance, and
     * rate() turns that into final chances, the ranked picks and the value tip. Reviews showed the model losing
     * most when it ranked runners itself against the market.
     *
     * {rating_value}, {rating_rules} and {bets_rule} come from MARKET_FORMAT, or from NO_ODDS_FORMAT for a race without
     * a usable market (MarketOdds::chances() is null): there the model gives its own win chances.
     */
    /** A guideline given this many importance points (0-10) or fewer must not shape a rating. */
    public const LOW_POINTS = 3;

    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "guideline_scores": [{"ref": "G1", "points": 0, "runners": [0], "why": "one short sentence: the fact in this race's data that makes it matter or not"}],
          "summary": "2-4 sentences: race shape, likely pace, key factors",
          "ratings": [
            {"number": 0, "name": "", {rating_value}, "confidence": "high|medium|low", "reason": "1-2 sentences: the evidence in the data for this rating",
             "advantages": ["short point in its favour, with a figure"], "risks": ["short point against it, with a figure"], "refs": ["G1", "C2", "P"]}
          ],
          "roughie": {"number": 0, "name": "", "reason": "", "advantages": [], "risks": [], "refs": []},
          "references": [{"ref": "G1", "how": "one sentence: what it made you do in this race"}],
          "avoid": [{"number": 0, "name": "", "reason": ""}],
          "bets": ["short suggested bets, e.g. \"#4 place\", \"4-7-2 trifecta box\""],
          "warnings": ["data gaps or risks, e.g. wet track, first-up runners, missing form"]
        }
        "guideline_scores" comes first, before you rate any runner: one entry for every house guideline given (G1, G2…), also those that
        do not matter here; empty when none are given. "points" from 0 to 10 = how important it is in THIS race, judged only on facts in the
        race data, not on how sensible it sounds: 0 = what it describes is not in this race; 1-3 = barely; 4-6 = applies to some runners but
        other factors matter more; 7-8 = clearly applies; 9-10 = a main factor of this race. "runners" = the numbers it applies to (empty
        when it is about the whole race or does not apply). "why" must name the fact. Do not give all of them similar points.
        Then let the points guide the ratings: do not cite or act on a guideline with {low} points or fewer; one with 4-6 supports a small
        adjustment at most; the higher the points, the more it may count. No guideline outweighs clear evidence in the data.
        {rating_rules}
        Every rated runner (and the roughie) gets 1-3 "advantages" and 1-3 "risks": short points that can be measured. Each one must have
        a figure in digits, copied from the data, and say what it is compared with: a time or speed, wins or placings out of a number of
        starts, a win rate, a weight, a price move, a rank in the field. "Best time 24.39s, 2nd fastest of 8" is right; "good form",
        "drifted in market" and "top-three standing" are not. A point without a figure, or with one that is not in the data, is thrown away.
        Each runner's "measured" lists such points, already worked out for you: use the ones that matter most, and add others from the
        data (e.g. a time or margin in the comment). They are facts, not reasons to adjust: the market knows them too.
        "draw_space" (greyhounds only) marks a runner with an empty box beside it after a scratching. An empty box on its inside is
        the bigger help: it can move towards the rail and take a shorter turn. An empty box on its outside only means less crowding.
        Weigh it with early speed (a slow beginner may not use the room) and the odds, which may already allow for it, and name it in
        that runner's advantages when it matters. It is a modest factor, not a reason on its own for a large adjustment.
        "refs": the ids of what shaped that rating, only from those given: house guidelines (G1, G2…), case notes from past race
        reviews (C1, C2…) and the winner profiles of past races like this one (P). Empty when none did. Never invent an id.
        "references": one entry per id you cited anywhere, saying how it changed your ratings in this race; empty when none.
        "roughie" is a longer-priced runner with a real case for a place; it may be null. {bets_rule}
        Use runner numbers and names exactly as given. Only include runners that are in the field and not scratched.
        TXT;

    private const MARKET_FORMAT = [
        '{rating_value}' => '"adjust": 0',
        '{rating_rules}' => <<<'TXT'
            The market is the baseline. Each runner's market_pct is its win chance implied by its odds, bookmaker margin removed.
            Over many races the market is more accurate than form reading: start from it and disagree only on specific evidence.
            Rules for "ratings":
            - Rate every runner with one of the 4 highest market_pct values, plus any other runner you would move.
            - "adjust" is your change to market_pct in percentage points, from -{max} to +{max}. Use 0 when the data gives no clear
              reason to disagree with the market. The reason must name the evidence (form, distance, track, condition, barrier,
              weight, jockey or driver, trainer, pace).
            The system turns the ratings into final win chances, ranks the picks from them and names a value bet only where the
            price beats the final chance: do not rank picks or name a value runner yourself.
            TXT,
        '{bets_rule}' => 'Suggest win bets only on runners you adjusted upward; otherwise prefer place or exotic bets.',
    ];

    private const NO_ODDS_FORMAT = [
        '{rating_value}' => '"chance": 0',
        '{rating_rules}' => <<<'TXT'
            This race has no odds yet (none, or too few runners are priced), so there is no market_pct and no market to start from.
            This replaces every instruction, also in the guidelines, to start from the market or adjust a market chance: where a
            guideline moves a runner up or down, move your own estimate instead. Never guess or invent odds, a favourite or a price move.
            Rules for "ratings":
            - Rate every runner in fields of 8 or fewer; in larger fields rate at least the 6 with the best chances.
            - "chance" is your own estimate of the runner's chance to win, in percent, from 1 to 90. The chances of the whole field,
              rated or not, add up to 100. The reason must name the evidence (form, distance, track, condition, barrier, weight,
              jockey or driver, trainer, pace). Keep the chances close together when the data does not separate the runners.
            The system ranks the picks from these chances: do not rank picks yourself. There is no value bet without odds.
            TXT,
        '{bets_rule}' => 'Without prices, prefer place or exotic bets and do not call any bet value.',
    ];

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?RacingFeeds $feeds = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->feeds    ??= new RacingFeeds();
    }

    /** True when the feature is switched on and a key + model are available. */
    public static function ready(): bool
    {
        return self::unavailableReason() === null;
    }

    /** Why the AI button cannot be used right now, or null when it can. */
    public static function unavailableReason(): ?string
    {
        return match (true) {
            ! (new AiFeatureService())->settings(self::FEATURE)['enabled'] => 'AI race analysis is switched off. An admin can turn it on under System → AI.',
            ! service('openRouterKey')->exists()                           => 'AI is not set up yet: an admin needs to save an OpenRouter API key under System → AI.',
            service('aiSettings')->modelFor(self::FEATURE) === null        => 'AI is not set up yet: an admin needs to choose a model under System → AI.',
            default                                                       => null,
        };
    }

    /**
     * @param bool $withoutOdds the user's choice to leave the odds out of a race that has them (withoutOdds())
     *
     * @return array{analysis: array, model: string, tokens: int, cost: ?float, cached: bool, generatedAt: string, race: string}
     */
    public function analyse(string $source, string $raceId, string $date, bool $force = false, bool $withoutOdds = false): array
    {
        $settings = $this->features->settings(self::FEATURE);

        if (! $settings['enabled']) {
            throw new InvalidArgumentException('AI race analysis is switched off. An admin can turn it on under System → AI.');
        }

        if ($source !== 'ladbrokes' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raceId)) {
            throw new InvalidArgumentException('AI analysis works on Ladbrokes races only.');
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }

        $cacheKey = $this->cacheKey($source, $raceId, $date, $withoutOdds);

        $hit      = $force ? null : cache($cacheKey);

        try {
            $race = $this->feeds->ladbrokesRace($raceId)['race'] ?? null;
        } catch (RuntimeException $e) {
            if (is_array($hit)) {
                return ['cached' => true] + $hit; // the feed is down: the recent answer is better than none
            }

            throw $e;
        }

        $noOdds = is_array($race) && MarketOdds::chances($race['runners'] ?? []) === null;
        $asSeen = $race; // with its odds, also when they are left out below: kept for measuring the variables

        // From here on nothing may see the prices: not the prompt, the profiles, the measured points or the ratings
        $held = [];
        if ($withoutOdds && is_array($race) && ! $noOdds) {
            foreach ($race['runners'] as $r) {
                $held[(string) ($r['number'] ?? '')] = MarketOdds::odds($r['odds'] ?? null);
            }
            $race   = self::withoutOdds($race);
            $noOdds = true;
        }

        // Reused only while the same runners are scratched, and not once odds have come up (or gone): that makes it out of date
        if (is_array($hit) && (! is_array($race)
            || (FieldChanges::scratched($race['runners'] ?? []) === FieldChanges::scratched($hit['preRace']['runners'] ?? [])
                && self::madeWithoutOdds($hit['analysis'] ?? []) === $noOdds))) {
            return ['cached' => true] + $hit;
        }

        if (! is_array($race) || empty($race['runners'])) {
            throw new RuntimeException('The race has no runners to analyse.');
        }

        $context = $this->raceContext($race);

        // Each runner's own profile (type and traits), and how it matches the winners of past races like this one
        $profileModel = new RaceProfileModel();
        try {
            $matches = $profileModel->runnerMatches($race, $raceId);
            $scores  = $profileModel->profileScores($race, $raceId); // null with too few past races
        } catch (\Throwable $e) {
            log_message('error', 'AI race analysis: runner profiles failed: {msg}', ['msg' => $e->getMessage()]);
            $matches = [];
            $scores  = null;
        }
        foreach ($context['runners'] ?? [] as $i => $r) {
            $m = $matches[(string) ($r['number'] ?? '')] ?? null;
            if ($m !== null) {
                $context['runners'][$i]['profile'] = $m['profile'];
                if ($m['match'] !== '') {
                    $context['runners'][$i]['profile_match'] = $m['match'];
                }
                if ($scores !== null) {
                    $context['runners'][$i]['profile_score'] = $m['score'];
                }
            }
        }

        // Advantages and risks with figures, worked out here: the AI builds on them and they fill the gaps it leaves
        $measured = MeasuredPoints::forField($race);
        foreach ($context['runners'] ?? [] as $i => $r) {
            $points = array_filter(array_map('array_values', $measured[(string) ($r['number'] ?? '')] ?? []));
            if ($points !== []) {
                $context['runners'][$i]['measured'] = $points;
            }
        }

        // The variables of each runner, with what past races say about them (Racing → Variables)
        $variables = ['runners' => [], 'text' => ''];
        try {
            $service = new VariableService();
            if ($service->settings()['enabled']) {
                $variables = $service->forRace($race, $noOdds, $noOdds ? [] : VariableStats::all());
            }
        } catch (\Throwable $e) {
            log_message('error', 'AI race analysis: variables failed: {msg}', ['msg' => $e->getMessage()]);
        }
        foreach ($context['runners'] ?? [] as $i => $r) {
            if (isset($variables['runners'][(string) ($r['number'] ?? '')])) {
                $context['runners'][$i]['variables'] = $variables['runners'][(string) $r['number']];
            }
        }

        $userParts = [
            ['type' => 'text', 'text' => "Race data (Ladbrokes), as shown on the form guide:\n"
                . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)],
            ...$this->features->contextParts(self::FEATURE),
            ['type' => 'text', 'text' => 'Analyse this race and give your tips in the JSON format described.'],
        ];

        // What won past races like this one (race and winner profiles made by post-race reviews)
        $profiles = $profileModel->promptBlock($race, $raceId);
        if ($profiles !== '') {
            array_splice($userParts, 1, 0, [['type' => 'text', 'text' => "Winner profiles (cite as P):\n" . $profiles
                . "\nEach runner in the race data has a \"profile\" (its type and traits, worked out the same way as these winners') and, where it"
                . ' has one, a "profile_match": the traits that won clearly more or less often than chance in these races, summed up as'
                . ' "profile_score" (above 0 matches these winners, below 0 does not; the highest is the best match). Use a match in that'
                . ' runner\'s advantages or risks and cite P. The samples are small: it must not override clear evidence in the form, the market'
                . ' or the speed map, and a trait about as common in winners as in the field is no reason to move a runner.']]);
        }

        // Patterns that beat the odds over many races (PatternStats). Usually none: then nothing is added. The variables
        // cover the same signs with more races, so with them the patterns are left out
        try {
            $patterns = $variables['text'] !== '' ? '' : PatternStats::promptBlock((string) ($race['discipline'] ?? ''));
        } catch (\Throwable $e) {
            log_message('error', 'AI race analysis: patterns failed: {msg}', ['msg' => $e->getMessage()]);
            $patterns = '';
        }
        if ($patterns !== '') {
            array_splice($userParts, count($userParts) - 1, 0, [['type' => 'text', 'text' => "Proven patterns: over all past races of this type these runners won clearly more or less often than their odds said.\n"
                . $patterns . "\nWhere a runner's \"measured\" points match one, a small adjustment in that direction is justified; name the pattern in the reason."]]);
        }

        if ($variables['text'] !== '') {
            array_splice($userParts, count($userParts) - 1, 0, [['type' => 'text', 'text' => $variables['text']]]);
        }

        // Case notes: the reviews of the past races most like this one, with their single-race lessons (weaker evidence)
        $cases = (new PastCases())->forRace($race, $raceId);
        if ($cases['text'] !== '') {
            array_splice($userParts, count($userParts) - 1, 0, [['type' => 'text', 'text' => $cases['text'] . "\n" . PastCases::PROMPT]]);
        }

        // Guidelines learned from post-race reviews (Racing → Guidelines), for this race type and distance
        $insights    = new ReviewInsightsService();
        $band        = RaceProfiler::preRaceKey($race)['distance_band'];
        $guidelines  = $insights->promptBlock((string) ($race['discipline'] ?? ''), $band);
        $guidelineId = $guidelines !== '' ? $insights->currentId() : null; // saved with the analysis: accuracy per version

        // What the analysis may cite: G1… guidelines, C1… case notes, P the winner profiles
        $sources = [];
        foreach ($insights->applied((string) ($race['discipline'] ?? ''), $band) as $ref => $text) {
            $sources[$ref] = ['kind' => 'guideline', 'text' => $text];
        }
        foreach ($cases['refs'] as $ref => $c) {
            $sources[$ref] = ['kind' => 'case', 'text' => $c['label'], 'analysis_id' => $c['id']];
        }
        if ($profiles !== '') {
            $sources['P'] = ['kind' => 'profiles', 'text' => 'Winner profiles of past races like this one'];
        }

        $config = config('Ai');
        $format = strtr(strtr(self::OUTPUT_FORMAT, $noOdds ? self::NO_ODDS_FORMAT : self::MARKET_FORMAT), ['{max}' => (string) max(0, $config->raceAnalysisMaxAdjust), '{low}' => (string) self::LOW_POINTS]);

        $reply = $this->ai->chatJson(self::FEATURE, [
            ['role' => 'system', 'content' => $settings['prompt'] . ($guidelines !== '' ? "\n\n" . $guidelines : '') . "\n\n" . $format],
            ['role' => 'user', 'content' => $userParts],
        ], $this->options());

        $data   = $this->decode($reply);
        $rating = $this->rate($data, $race['runners'], $config, array_keys($sources));

        $result = [
            // with the profile match scores shown on the form guide, so later reviews can see how the best match ran
            'analysis'    => MeasuredPoints::apply($this->clean($data, $race['runners'], $rating, $sources), $measured,
                json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . $profiles) + ($scores !== null ? ['profile_match' => $scores] : [])
                + ($held !== [] ? ['odds_withheld' => true] : []),
            'model'       => $reply['model'],
            'tokens'      => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'        => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'generatedAt' => date('c'),
            'race'        => (string) ($race['title'] ?? ''),
            'discipline'  => (string) ($race['discipline'] ?? ''),
            'meeting'     => (string) ($race['meeting'] ?? ''),
            'preRace'     => MeasuredPoints::addTopics($this->preRace($race, $rating, $held), $measured),
            'guidelineId' => $guidelineId,
            'caseIds'     => $cases['ids'],
        ];

        if ($variables['text'] !== '') {
            $result['analysis'] = VariableService::apply($result['analysis'], $variables['runners'], VariableService::used($data, $variables['runners']));
        }

        // The facts of this moment, to measure the variables on once the race has run. Without odds there is nothing to compare with
        if (empty($asSeen['resulted']) && MarketOdds::chances($asSeen['runners']) !== null) {
            try {
                (new RaceFactModel())->keep($source, $raceId, $date, $asSeen);
            } catch (\Throwable $e) {
                log_message('error', 'Race facts not kept for {race}: {msg}', ['race' => $raceId, 'msg' => $e->getMessage()]);
            }
        }

        cache()->save($cacheKey, $result, self::CACHE_TTL);

        return ['cached' => false] + $result;
    }

    /** True when an analysis was made without odds: its win chances are the AI's own estimate, not an adjusted market. */
    public static function madeWithoutOdds(array $analysis): bool
    {
        return ($analysis['baseline'] ?? '') === 'ai';
    }

    /**
     * The race as the feed sends one that has no prices yet: every runner's odds 0 and no "Price moves" line, so an
     * analysis without odds gets the same input whether the prices are missing or were left out by choice.
     */
    public static function withoutOdds(array $race): array
    {
        foreach ($race['runners'] ?? [] as $i => $r) {
            $race['runners'][$i]['odds']    = 0;
            $race['runners'][$i]['details'] = array_values(array_filter($r['details'] ?? [],
                static fn ($d) => ! str_starts_with((string) $d, 'Price moves:')));
        }

        return $race;
    }

    /**
     * The analysis last shown for this race under the current model and settings, without calling the AI.
     * Saving reads it from here so what is stored is what the server produced, not what a client sent.
     */
    public function cachedResult(string $source, string $raceId, string $date, bool $withoutOdds = false): ?array
    {
        $hit = cache($this->cacheKey($source, $raceId, $date, $withoutOdds));

        return is_array($hit) ? $hit : null;
    }

    private function cacheKey(string $source, string $raceId, string $date, bool $withoutOdds): string
    {
        $model  = service('aiSettings')->modelFor(self::FEATURE) ?? '';
        $config = config('Ai');
        $rules  = "mb6:{$config->raceAnalysisMaxAdjust}/{$config->valueMinEdge}/{$config->valueMinChance}";

        return 'ai_race_' . md5(implode('|', [$source, $raceId, $date, $model, $this->features->fingerprint(self::FEATURE), $rules,
            (new ReviewInsightsService())->fingerprint(), (new VariableService())->fingerprint(), ...($withoutOdds ? ['without-odds'] : [])]));
    }

    private function options(): array
    {
        $config  = config('Ai');
        $options = ['temperature' => 0.3, 'max_tokens' => $config->raceAnalysisMaxTokens];

        if (in_array($config->raceAnalysisReasoning, ['low', 'medium', 'high'], true)) {
            $options['reasoning'] = ['effort' => $config->raceAnalysisReasoning];
        }

        return $options;
    }

    /** The race as the model sees it: everything on the page except results, silks and ids. Also used by the post-race review. */
    public function raceContext(array $race): array
    {
        $runners = [];
        $market  = MarketOdds::chances($race['runners']);
        $space   = self::drawSpace($race);

        foreach ($race['runners'] as $r) {
            $runners[] = array_filter([
                'number'    => $r['number'] ?? null,
                'name'      => $r['name'] ?? '',
                'scratched' => ! empty($r['scratched']) ?: null,
                'barrier'   => $r['barrier'] ?? null,
                'draw_space' => empty($r['scratched']) && isset($r['number']) ? ($space[(string) $r['number']] ?? null) : null,
                'age_sex'   => trim((! empty($r['age']) ? $r['age'] . 'yo ' : '') . ($r['sex'] ?? '')),
                'weight'    => $r['weight'] ?? '',
                'jockey'    => $r['jockey'] ?? '',
                'trainer'   => $r['trainer'] ?? '',
                'form'      => $r['form'] ?? '',
                'odds'      => $r['odds'] ?? null,
                'market_pct' => isset($r['number'], $market[(string) $r['number']]) ? round($market[(string) $r['number']] * 100, 1) : null,
                'comment'   => $r['comment'] ?? '',
                'details'   => $r['details'] ?? [],
                'recent'    => $r['recent'] ?? [],
            ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
        }

        return array_filter([
            'race'       => $race['title'] ?? '',
            'start'      => $race['start'] ?? null,
            'distance_m' => $race['distance'] ?? null,
            'status'     => ! empty($race['resulted']) ? 'already run (results hidden — analyse as pre-race)' : ($race['status'] ?? ''),
            'conditions' => $race['info'] ?? [],
            'comment'    => $race['comment'] ?? '',
            'runners'    => $runners,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * Greyhounds with an empty box beside them after a scratching, as a sentence per runner number.
     *
     * Greyhounds only: their boxes stay empty, while the feed renumbers thoroughbred barriers once a runner is
     * scratched (the field moves in, no gap), and harness fields may be moved in too. Boxes are numbered from the
     * inside rail whichever way the track runs, so the runner drawn outside the gap always gains the inside room;
     * the direction only decides whether that is on its left or its right. A box taken by a reserve is not empty.
     *
     * @return array<string, string>
     */
    public static function drawSpace(array $race): array
    {
        if (($race['discipline'] ?? '') !== 'G') {
            return [];
        }

        $taken = $empty = [];
        foreach ($race['runners'] ?? [] as $r) {
            $box = (int) ($r['barrier'] ?? 0);
            if ($box < 1 || ! isset($r['number'])) {
                continue;
            }
            if (empty($r['scratched'])) {
                $taken[$box] = (string) $r['number'];
            } else {
                $empty[$box] = true;
            }
        }
        $empty = array_diff_key($empty, $taken);

        $turn = '';
        foreach ($race['info'] ?? [] as $line) {
            if (is_string($line) && preg_match('/^Direction: (left|right)-handed/i', $line, $m)) {
                $turn = strtolower($m[1]);
            }
        }
        $outer = ['left' => 'right', 'right' => 'left'][$turn] ?? '';

        $out = [];
        foreach ($taken as $box => $number) {
            $notes = [];
            if (isset($empty[$box - 1])) {
                $notes[] = 'Box ' . ($box - 1) . ' on its inside' . ($turn !== '' ? " (its {$turn})" : '') . ' is empty: room to move towards the rail'
                    . ($turn !== '' ? " on the {$turn}-handed turn" : '') . '.';
            }
            if (isset($empty[$box + 1])) {
                $notes[] = 'Box ' . ($box + 1) . ' on its outside' . ($outer !== '' ? " (its {$outer})" : '') . ' is empty: less crowding from that side.';
            }
            if ($notes !== []) {
                $out[$number] = implode(' ', $notes);
            }
        }

        return $out;
    }

    /** The JSON object of a chatJson() reply, or an error that says why there is none. */
    private function decode(array $reply): array
    {
        $content = $reply['content'];
        $data    = $reply['data'];

        if (! is_array($data) && $reply['finish'] === 'length') {
            log_message('error', 'AI race analysis: {model} hit the output limit (content {len} chars, reasoning {rlen} chars).', [
                'model' => $reply['model'], 'len' => strlen($content), 'rlen' => strlen($reply['reasoning']),
            ]);

            throw new RuntimeException('The AI ran out of reply space before finishing (it spent it thinking). Try again, or choose a non-reasoning model under System → AI.');
        }

        if (! is_array($data)) {
            log_message('error', 'AI race analysis: unreadable reply from {model} (finish: {finish}, content {len} chars, reasoning {rlen} chars): {preview} … {tail}', [
                'model' => $reply['model'], 'finish' => $reply['finish'] ?: '?', 'len' => strlen($content), 'rlen' => strlen($reply['reasoning']),
                'preview' => mb_substr($content, 0, 400), 'tail' => mb_substr($content, -200),
            ]);
            throw new RuntimeException('The AI reply could not be read. Try again, or choose a different model under System → AI.');
        }

        return $data;
    }

    /**
     * Final win chances from the market baseline and the model's ratings, and the picks and value tip ranked from them.
     *
     * Chance = market + adjust (clamped to ±$raceAnalysisMaxAdjust points), renormalised over the field. Unrated
     * runners keep their market chance. Without a market (baseline 'ai'): the model's own "chance" for the rated
     * runners; the others share what is left of 100%, but never get more than the lowest rated one. No value tip then.
     * Value = the runner with the best expected return (chance × odds − 1), if it reaches $valueMinEdge and its
     * chance $valueMinChance.
     *
     * @return array{baseline: string, picks: list<array>, value: ?array, chances: array<string, float>, market: array<string, float>, adjust: array<string, int>}
     */
    public function rate(array $data, array $runners, \Config\Ai $config, ?array $refs = null): array
    {
        $market = MarketOdds::chances($runners) ?? [];
        $noOdds = $market === [];

        $field = [];
        foreach ($runners as $r) {
            if (empty($r['scratched']) && isset($r['number'])) {
                $field[(string) $r['number']] = $r;
            }
        }

        $ratings = [];
        foreach ((array) ($data['ratings'] ?? []) as $x) {
            $n = is_array($x) ? self::text($x['number'] ?? '', 10) : '';
            if (! isset($field[$n]) || isset($ratings[$n])) {
                continue;
            }
            $confidence  = strtolower(self::text($x['confidence'] ?? '', 10));
            $chance      = rtrim(self::text($x['chance'] ?? '', 10), '% ');
            $ratings[$n] = [
                'chance'     => is_numeric($chance) ? (float) $chance : null,
                'adjust'     => is_numeric($x['adjust'] ?? null) ? (float) $x['adjust'] : null,
                'confidence' => in_array($confidence, ['high', 'medium', 'low'], true) ? $confidence : '',
                'reason'     => self::text($x['reason'] ?? ''),
            ] + self::points($x, $refs);
        }

        if ($ratings === []) {
            throw new RuntimeException('The AI did not rate any runners in this race. Try again.');
        }

        $max = max(0, $config->raceAnalysisMaxAdjust);
        $p   = $adjust = [];

        if ($noOdds) {
            $p = $this->ownChances($ratings, $field);
        }

        foreach ($noOdds ? [] : array_keys($field) as $n) {
            $n = (string) $n;
            if (! isset($market[$n])) {
                $p[$n] = 0.01; // an unpriced runner in a priced race

                continue;
            }
            $a          = max(-$max, min($max, $ratings[$n]['adjust'] ?? 0.0));
            $adjust[$n] = (int) round($a);
            $p[$n]      = max(0.005, $market[$n] + $a / 100);
        }

        $total = array_sum($p);
        $p     = array_map(static fn ($v) => $v / $total, $p);

        // Highest chance first; ties go to the shorter price, then the lower number
        $order = array_map('strval', array_keys($p));
        usort($order, static fn ($a, $b) => [$p[$b], $market[$b] ?? 0, (int) $a] <=> [$p[$a], $market[$a] ?? 0, (int) $b]);

        $pct   = static fn (?float $v): ?int => $v === null ? null : (int) round($v * 100);
        $entry = function (string $n) use ($field, $ratings, $market, $adjust, $p, $pct, $noOdds): array {
            $x = $ratings[$n] ?? null;

            return [
                'number'     => $n,
                'name'       => (string) $field[$n]['name'],
                'reason'     => $x['reason'] ?? ($noOdds ? 'Not rated by the AI: given a share of the chance left over.' : 'Not rated by the AI: ranked on the market.'),
                'confidence' => $x['confidence'] ?? '',
                'win_chance' => $pct($p[$n]) . '%',
                'chance'     => $pct($p[$n]),
                'market_pct' => $pct($market[$n] ?? null),
                'adjust'     => $adjust[$n] ?? null,
                'advantages' => $x['advantages'] ?? [],
                'risks'      => $x['risks'] ?? [],
                'refs'       => $x['refs'] ?? [],
            ];
        };

        $picks = array_map($entry, array_slice($order, 0, count($field) >= 8 ? 4 : 3));

        // Why each pick sits where it does: the system ranks on the final chances, so say so with the neighbours
        foreach ($picks as $i => &$pick) {
            $pick['rank_reason'] = self::rankReason($i, $order, $p, $market, $adjust, $field);
        }
        unset($pick);

        $value = null;
        $best  = $config->valueMinEdge;
        foreach ($noOdds ? [] : $order as $n) {
            $odds = MarketOdds::odds($field[$n]['odds'] ?? null);
            if ($odds === null || $p[$n] * 100 < $config->valueMinChance) {
                continue;
            }
            $edge = $p[$n] * $odds - 1;
            if ($edge >= $best) {
                $best  = $edge + 1e-9;
                $value = ['number' => $n, 'odds' => $odds, 'edge' => $edge];
            }
        }

        if ($value !== null) {
            $v     = $entry($value['number']);
            $value = $v + ['odds' => $value['odds'], 'edge' => (int) round($value['edge'] * 100)];
            $value['reason'] = trim(($ratings[$v['number']]['reason'] ?? '') . sprintf(
                ' Rated %d%% to win; at $%s the price needs only %d%% (expected return +%d%%).',
                $v['chance'], rtrim(rtrim(number_format($value['odds'], 2, '.', ''), '0'), '.'), (int) round(100 / $value['odds']), $value['edge'],
            ));
        }

        return [
            'baseline' => $noOdds ? 'ai' : 'market',
            'picks'    => $picks,
            'value'    => $value,
            'chances'  => $p,
            'market'   => $market,
            'adjust'   => $adjust,
        ];
    }

    /**
     * Win chances (0-1, not yet adding up to 1) for a race without odds, from the model's own "chance" per rated runner.
     *
     * @param array<string, array{chance: ?float}> $ratings
     *
     * @return array<string, float>
     */
    private function ownChances(array $ratings, array $field): array
    {
        $p = [];
        foreach ($ratings as $n => $x) {
            if ($x['chance'] !== null) {
                $p[(string) $n] = max(1.0, min(90.0, $x['chance'])) / 100;
            }
        }
        if ($p === []) {
            throw new RuntimeException('This race was analysed without odds and the AI gave no win chances. Try again.');
        }

        $rest  = array_diff_key($field, $p);
        $share = $rest === [] ? 0.0 : max(0.005, min(min($p), (1 - array_sum($p)) / count($rest)));
        foreach (array_keys($rest) as $n) {
            $p[(string) $n] = $share;
        }

        return $p;
    }

    /**
     * The advantages, risks and cited references of one rated runner, cleaned: up to 3 short points each, and refs
     * only from $refs (the ids the prompt offered; null = any id shaped like G1, C1 or P).
     *
     * @return array{advantages: list<string>, risks: list<string>, refs: list<string>}
     */
    public static function points(mixed $x, ?array $refs = null): array
    {
        $x    = is_array($x) ? $x : [];
        $list = static fn ($v) => array_values(array_filter(array_map(static fn ($s) => self::text($s, 200), array_slice((array) $v, 0, 3))));

        $cited = [];
        foreach ((array) ($x['refs'] ?? []) as $r) {
            $r = strtoupper(self::text($r, 6));
            if (($refs === null ? preg_match('/^(?:[GC]\d{1,2}|P)$/', $r) : in_array($r, $refs, true)) && ! in_array($r, $cited, true)) {
                $cited[] = $r;
            }
        }

        return ['advantages' => $list($x['advantages'] ?? []), 'risks' => $list($x['risks'] ?? []), 'refs' => $cited];
    }

    /**
     * "Ranked 2nd: final win chance 24% (market 20%, AI +4). Behind #3 (30%), ahead of #5 (18%)."
     *
     * @param list<string>          $order runner numbers, highest final chance first
     * @param array<string, float>  $p     final chances (0-1)
     * @param array<string, float>  $market market chances (0-1)
     * @param array<string, int>    $adjust the AI's adjustments, in points
     */
    public static function rankReason(int $i, array $order, array $p, array $market, array $adjust, array $field): string
    {
        $pct  = static fn (float $v) => (int) round($v * 100) . '%';
        $n    = $order[$i];
        $name = static fn (string $k) => '#' . $k . (isset($field[$k]['name']) ? ' ' . $field[$k]['name'] : '');
        $adj  = $adjust[$n] ?? 0;

        $text = 'Ranked ' . (['1st', '2nd', '3rd', '4th'][$i] ?? ($i + 1) . 'th') . ': final win chance ' . $pct($p[$n])
            . (isset($market[$n]) ? ' (market ' . $pct($market[$n]) . ($adj !== 0 ? ', AI ' . ($adj > 0 ? '+' : '') . $adj : ', not adjusted') . ')'
                : ($market === [] ? ' (no odds: the AI\'s own estimate)' : ' (no price)')) . '.';

        $near = [];
        if ($i > 0) {
            $near[] = 'behind ' . $name($order[$i - 1]) . ' (' . $pct($p[$order[$i - 1]]) . ')';
        }
        if (isset($order[$i + 1])) {
            $next   = $order[$i + 1];
            $near[] = 'ahead of ' . $name($next) . ' (' . $pct($p[$next]) . ')';
        }

        return $text . ($near !== [] ? ' ' . ucfirst(implode(', ', $near)) . '.' : '');
    }

    /**
     * The guidelines, case notes and winner profiles the analysis cited, in the order offered (G…, C…, P): what each
     * is, how the AI says it used it, and which tipped runners cite it. Only ids that were offered and cited.
     *
     * @param array<string, array{kind: string, text: string, analysis_id?: string}> $sources what the prompt offered, by id
     * @param list<?array>                                                           $tips    picks, value and roughie
     *
     * @return list<array{ref: string, kind: string, text: string, how: string, runners: list<string>, analysis_id?: string}>
     */
    public static function references(mixed $listed, array $sources, array $tips): array
    {
        $how = [];
        foreach ((array) $listed as $r) {
            $id = is_array($r) ? strtoupper(self::text($r['ref'] ?? '', 6)) : '';
            if (isset($sources[$id]) && ! isset($how[$id])) {
                $how[$id] = self::text($r['how'] ?? '', 300);
            }
        }

        $runners = [];
        foreach ($tips as $t) {
            foreach (is_array($t) ? ($t['refs'] ?? []) : [] as $id) {
                if (! in_array((string) $t['number'], $runners[$id] ?? [], true)) {
                    $runners[$id][] = (string) $t['number'];
                }
            }
        }

        $out = [];
        foreach ($sources as $id => $s) {
            if (isset($how[$id]) || isset($runners[$id])) {
                $out[] = ['ref' => (string) $id, 'kind' => $s['kind'], 'text' => $s['text'], 'how' => $how[$id] ?? '', 'runners' => $runners[$id] ?? []]
                    + (isset($s['analysis_id']) ? ['analysis_id' => $s['analysis_id']] : []);
            }
        }

        return $out;
    }

    /**
     * The importance points (0-10) the AI gave each guideline for this race before rating the runners. Every guideline
     * offered has an entry; points is null when the AI skipped it. used = the analysis cited it.
     *
     * @param array<string, array{kind: string, text: string}> $sources what the prompt offered, by id
     * @param list<string>                                     $field   numbers of the runners in the race
     * @param list<string>                                     $used    ids the analysis cited
     *
     * @return list<array{ref: string, text: string, points: ?int, why: string, runners: list<string>, used: bool}>
     */
    public static function guidelineScores(mixed $scores, array $sources, array $field, array $used): array
    {
        $given = [];
        foreach ((array) $scores as $s) {
            $id = is_array($s) ? strtoupper(self::text($s['ref'] ?? '', 6)) : '';
            $given[$id] ??= $s;
        }

        $out = [];
        foreach ($sources as $id => $source) {
            if ($source['kind'] !== 'guideline') {
                continue;
            }
            $s       = $given[$id] ?? [];
            $points  = preg_replace('~\s*/\s*10$~', '', self::text($s['points'] ?? '', 10)); // "7/10" is 7
            $numbers = array_map(static fn ($n) => self::text($n, 10), (array) ($s['runners'] ?? []));
            $out[]   = [
                'ref'     => (string) $id,
                'text'    => $source['text'],
                'points'  => is_numeric($points) ? max(0, min(10, (int) round((float) $points))) : null,
                'why'     => self::text($s['why'] ?? '', 300),
                'runners' => array_values(array_unique(array_intersect($numbers, $field))),
                'used'    => in_array((string) $id, $used, true),
            ];
        }

        return $out;
    }

    /** Never trust the model: keep known keys, plain strings, and only runners that are in the field. */
    private function clean(array $data, array $runners, array $rating, array $sources = []): array
    {
        $field = [];

        foreach ($runners as $r) {
            if (empty($r['scratched']) && isset($r['number'])) {
                $field[(string) $r['number']] = (string) $r['name'];
            }
        }

        $runner = static function ($item) use ($field): ?array {
            if (! is_array($item)) {
                return null;
            }

            $number = self::text($item['number'] ?? '', 10);

            if (! isset($field[$number])) {
                return null;
            }

            return ['number' => $number, 'name' => $field[$number], 'reason' => self::text($item['reason'] ?? '')];
        };

        $list    = static fn ($v, int $max) => array_values(array_filter(array_map(static fn ($s) => self::text($s, 300), array_slice((array) $v, 0, $max))));
        $refKeys = array_keys($sources);
        $roughie = $runner($data['roughie'] ?? null);
        if ($roughie !== null) {
            $roughie += self::points($data['roughie'], $refKeys);
        }

        // Cited anywhere, also for a rated runner that did not make the picks
        $references = self::references($data['references'] ?? [], $sources, [...$rating['picks'], $rating['value'], $roughie]);
        $used       = array_column($references, 'ref');
        foreach ((array) ($data['ratings'] ?? []) as $x) {
            $used = [...$used, ...self::points($x, $refKeys)['refs']];
        }

        return [
            'guideline_scores' => self::guidelineScores($data['guideline_scores'] ?? [], $sources, array_map('strval', array_keys($field)), $used),
            'summary'  => self::text($data['summary'] ?? '', 1200),
            'baseline' => $rating['baseline'],
            'picks'    => $rating['picks'],
            'value'    => $rating['value'],
            'roughie'  => $roughie,
            'references' => $references,
            // the system ranks the picks, so the AI's avoid list can name one of them: reviews flagged that contradiction
            'avoid'    => array_values(array_filter(array_map($runner, array_slice((array) ($data['avoid'] ?? []), 0, 4)),
                static fn ($x) => $x !== null && ! in_array($x['number'], array_column($rating['picks'], 'number'), true))),
            'bets'     => $list($data['bets'] ?? [], 6),
            'warnings' => $list($data['warnings'] ?? [], 6),
        ];
    }

    /**
     * What the race looked like when the analysis was made, for judging it later: the odds the model saw
     * (the result snapshot only has the post-race prices), the market and final chances, and time to the jump.
     * "held" = the price of a runner when the user left the odds out: the analysis never saw it, but the profile of
     * the race's winner (RaceProfiler) still needs it.
     *
     * @param array<string, ?float> $held
     */
    private function preRace(array $race, array $rating, array $held = []): array
    {
        $start   = isset($race['start']) ? strtotime((string) $race['start']) : false;
        $runners = [];

        foreach ($race['runners'] as $r) {
            $n         = (string) ($r['number'] ?? '');
            $runners[] = array_filter([
                'n'    => $n,
                'nm'   => $r['name'] ?? null,
                'scr'  => ! empty($r['scratched']) ? 1 : null,
                'odd'  => MarketOdds::odds($r['odds'] ?? null),
                'held' => $held[$n] ?? null,
                'mkt'  => isset($rating['market'][$n]) ? round($rating['market'][$n] * 100, 1) : null,
                'prob' => isset($rating['chances'][$n]) ? round($rating['chances'][$n] * 100, 1) : null,
                'adj'  => $rating['adjust'][$n] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }

        return [
            'captured_at'     => date('c'),
            'start'           => $start !== false ? date('c', $start) : null,
            'minutes_to_jump' => $start !== false ? (int) round(($start - time()) / 60) : null,
            'baseline'        => $rating['baseline'],
            'runners'         => $runners,
        ];
    }

    private static function text(mixed $v, int $max = 600): string
    {
        return mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
    }
}
