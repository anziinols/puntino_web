<?php

namespace App\Libraries;

use App\Models\AiGuidelineModel;
use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * Guidelines learnt from post-race reviews (Racing → Guidelines, feature key: review_insights).
 *
 * An admin (or the review trigger) has the AI read the post-race reviews and propose changes to the current
 * guidelines: refine, merge, add, or retire one that fails. The system applies them (GuidelineUpdater), keeps the
 * rest word for word and brings back guidelines of past versions with a proven record. Each update is saved as a new
 * version in ai_guidelines; the newest one is attached to the race analysis prompt (promptBlock()), filtered to the
 * race type.
 * Only guidelines: how the tips are doing and what to fix in the system is ReviewAnalysisService.
 * Admins can also edit the list by hand, which saves a new version too, and have the AI draft changes to the
 * list or to this feature's prompt from the additional context they typed (draftGuidelines(), draftPrompt()).
 */
class ReviewInsightsService
{
    public const FEATURE = 'review_insights';

    /** applies_to values: all races or one discipline (RacingFeeds: T, H, G), added to the race analysis prompt. */
    public const SCOPES = ['all' => 'All races', 'T' => 'Thoroughbred', 'H' => 'Harness', 'G' => 'Greyhound'];

    /** Scope of guidelines for the removed tip decision model: older versions still hold some; they are dropped. */
    private const REMOVED_SCOPE = 'D';

    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "changes": [
            {"action": "refine", "id": "G2", "text": "the improved wording", "reviews": ["R3"], "reason": "what went wrong and how this fixes it"},
            {"action": "merge", "id": "P1", "into": "G3", "reviews": [], "reason": "one short sentence"},
            {"action": "retire", "id": "G4", "reviews": ["R7"], "reason": "one short sentence"},
            {"action": "add", "text": "one concrete instruction", "applies_to": "all|T|H|G", "distance": "distance band name, or empty", "tag": "error tag it fixes, or empty", "direction": "overrated|underrated|", "reviews": ["R1", "R4", "R9"], "reason": "one short sentence"}
          ],
          "summary": "1-3 sentences: what changed and why, or why nothing needed to"
        }
        Work in this order: 1. study every guideline in use, its record and the past ones with their results; 2. decide for each
        possible change whether it is necessary; 3. list only the necessary ones. An empty "changes" list is a good answer.
        Every guideline you leave out stays in use word for word, so do not repeat it.
        G… are the guidelines in use, P… proven ones from past versions that the system is bringing back. Each has its measured
        "record" and "status". R… are the reviews.
        The system refuses changes the records do not support:
        - "proven": locked. It brings hits, so it is never changed.
        - "new": cited in too few races to judge. Leave it alone.
        - "mixed": its record does not show that it fails. Leave it alone.
        - "failing": hurts more than it helps and hits less than usual. Only these may be refined, merged away or retired, and
          "reviews" must name at least one review from its "hurt_in" list.
        - "retiring": keeps hurting. The system retires it now unless you refine it (same rule for "reviews"). Refine it only when
          the reviews show exactly what to fix.
        - "no_effect": mostly made no difference. Leave it alone.
        "version" and "earlier_versions" show how each wording of the same guideline did: when a change made it worse, keep what
        worked in the better version and drop what the change added.
        refine: fix what made it fail, keeping its purpose. Give applies_to and distance only to change them.
        merge: "id" says the same as "into" and goes; "into" keeps its wording. A P… one may also go when "into" is proven.
        retire: a failing one that cannot be fixed, or a P… one that no longer fits how the system works.
        add: a pattern no guideline covers yet. At most {new} per update, best first.
        applies_to: all = every race, T = thoroughbred, H = harness, G = greyhound. Use "all" only when the reviews behind the
        guideline come from more than one race type; otherwise give that type. A guideline about one kind of race (e.g. staying
        trips, short sprints) must not reach other kinds.
        distance: only with a single race type, when every review behind the guideline is from one distance band (each review gives
        its "distance_band"): T short sprint|sprint|middle|staying, H sprint|middle|long, G short|middle|long. Empty otherwise.
        The system narrows applies_to and distance itself when the tagged reviews all come from one race type or band.
          Never suggest again a past one that failed or that an admin removed, in any wording.
        reviews: the ids of the reviews that show the problem. An addition needs at least {min} that show the same pattern, from races
        it applies to: the system counts them.
        tag / direction: the error tag (and direction) from the measured error counts that the guideline corrects. Give one whenever a
        guideline matches a tag: the system then counts its support from the tagged reviews itself. Never tag a guideline
        luck or data_gap: those are not analysis errors. Prefer guidelines for the most frequent tags. Only guidelines on how to rate runners against the market: the system ranks the picks, picks
        the value tip and keeps the avoid list consistent itself. The tip decision model has been removed.
        TXT;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?AiGuidelineModel $guidelines = null,
        private ?RaceAnalysisModel $analyses = null,
    ) {
        $this->ai         ??= service('openRouter');
        $this->features   ??= new AiFeatureService();
        $this->guidelines ??= new AiGuidelineModel();
        $this->analyses   ??= new RaceAnalysisModel();
    }

    /** The guidelines in use: decoded list plus the version row, or null. */
    public function current(): ?array
    {
        try {
            $row = $this->guidelines->current();
        } catch (\Throwable $e) {
            // e.g. the ai_guidelines migration has not been run yet: analyses carry on without guidelines
            log_message('error', 'AI guidelines could not be read: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }

        $list = json_decode((string) ($row['guidelines'] ?? ''), true) ?: [];

        return $row === null ? null : [
            'list'    => array_values(array_filter($list, static fn ($g) => ($g['applies_to'] ?? '') !== self::REMOVED_SCOPE)),
            'reportData' => json_decode((string) ($row['report'] ?? ''), true) ?: null,
        ] + $row;
    }

    /**
     * The post-race reviews to work from, what the system measured over them, and all of it as message parts for the AI
     * (used by the guideline update; ReviewAnalysisService reads every review, in parts). In the parts the reviews are named R1, R2… in order.
     *
     * @param string|null $from       only reviews written from this time on (UTC, Y-m-d H:i:s); null = all
     * @param bool        $marketOnly only reviews of analyses made on the market baseline
     *
     * @return array{reviews: list<array>, range: array, stats: array, errors: array, versions: array, parts: list<array>}
     */
    public function reviewData(?string $from, bool $marketOnly): array
    {
        $max     = config('Ai')->insightsMaxReviews;
        $reviews = $this->analyses->reviewed($max, $from, $marketOnly);

        if ($reviews === []) {
            throw new InvalidArgumentException(self::nothingFound($from, $marketOnly));
        }

        $data = $this->measured($reviews, $from, $marketOnly, count($reviews) >= $max);

        $data['parts'][] = $this->reviewsPart($reviews);

        return $data;
    }

    /**
     * What the system measured over these reviews, without the reviews themselves in the parts.
     *
     * @return array{reviews: list<array>, range: array, stats: array, errors: array, versions: array, parts: list<array>}
     */
    public function measured(array $reviews, ?string $from, bool $marketOnly, bool $capped = false): array
    {
        // What was read, kept with the result: the range asked for and the reviews actually found
        $times = array_column($reviews, 'reviewed_at');
        $range = [
            'from'        => $from,
            'to'          => date('Y-m-d H:i:s'),
            'market_only' => $marketOnly,
            'first'       => min($times),
            'last'        => max($times),
            'capped'      => $capped,
        ];

        $stats    = $this->stats($reviews);
        $errors   = $this->errorCounts($reviews);
        $versions = $this->versionStats($reviews);

        return ['reviews' => $reviews, 'range' => $range, 'stats' => $stats, 'errors' => $errors, 'versions' => $versions, 'parts' => [
            ['type' => 'text', 'text' => 'Measured performance over these reviews (worked out by the system, exact). They were written from '
                . $range['first'] . ' to ' . $range['last'] . ' UTC' . ($marketOnly ? ', all of analyses made on the market baseline' : '') . ":\n" . $this->json($stats)],
            ['type' => 'text', 'text' => 'Error tags counted by the system over these reviews (exact; reviews written before tags existed have none). '
                . 'Per tag: reviews showing it, by direction and by race type (T thoroughbred, H harness, G greyhound):' . "\n" . $this->json($errors)],
            ['type' => 'text', 'text' => 'Accuracy by guideline version (exact): the guidelines attached when each analysis was made; "none" = no guidelines. '
                . "Lower error_score is better; error_vs_market_pct above 0 means better than the market alone:\n" . $this->json($versions)],
        ]];
    }

    /** The reviews as one message part for the AI, named R1, R2… in order. */
    public function reviewsPart(array $reviews): array
    {
        return ['type' => 'text', 'text' => 'Post-race reviews, newest first (' . count($reviews) . "). Each has the tips, where they finished, and the market at analysis time when it was recorded:\n"
            . $this->json(array_map(fn ($r, $i) => ['id' => 'R' . ($i + 1)] + $this->compact($r), $reviews, array_keys($reviews)))];
    }

    /**
     * Ids of every review that matches, newest first.
     *
     * @return list<string>
     */
    public function matchingIds(?string $from, bool $marketOnly): array
    {
        return $this->analyses->reviewedIds($from, $marketOnly) ?: throw new InvalidArgumentException(self::nothingFound($from, $marketOnly));
    }

    /** @param list<string> $ids */
    public function reviewsById(array $ids): array
    {
        return $this->analyses->reviewedByIds($ids);
    }

    private static function nothingFound(?string $from, bool $marketOnly): string
    {
        return $from !== null || $marketOnly
            ? 'No post-race reviews match that choice. Pick an earlier start time' . ($marketOnly ? ' or include older analyses.' : '.')
            : 'There are no post-race reviews yet. Review some analyses on the form guide first.';
    }

    /**
     * Has the AI propose changes to the current guidelines from the reviews, applies them (GuidelineUpdater) and saves
     * the result as a new version. The current guidelines stay in use unless a change says otherwise.
     *
     * @param string|null $from       only reviews written from this time on (UTC, Y-m-d H:i:s); null = all
     * @param bool        $marketOnly only reviews of analyses made on the market baseline
     * @param array<string, int> $focus categories the review trigger found recurring since the current guidelines
     *                                  (ReviewTriggerService): category => reviews; the update must address them
     *
     * @return array the saved version (as current() returns it); when no change was needed, the current one with
     *               'unchanged' => true and this run's model, tokens, cost and review_count
     */
    public function generate(?string $userId, ?string $from = null, bool $marketOnly = false, array $focus = []): array
    {
        $config = config('Ai');
        ['reviews' => $reviews, 'range' => $range, 'errors' => $errors, 'versions' => $versions, 'parts' => $parts] = $this->reviewData($from, $marketOnly);
        $current = $this->current();

        // Track records come from every review, not only the ones read now: past versions were used in older races
        $past    = $this->versions();
        $records = GuidelineUpdater::records($this->analyses->reviewed(self::TRACK_REVIEWS, null, $marketOnly), $past);
        $start   = GuidelineUpdater::start($current['list'] ?? [], $past, $records, $config);

        $hurtIn  = GuidelineUpdater::hurtIn($reviews);

        $messages = [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n"
                . strtr(self::OUTPUT_FORMAT, ['{min}' => (string) $config->insightsMinSupport, '{new}' => (string) $config->insightsMaxNew])],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => $this->startText($start['entries'], $records, $hurtIn, $start['lineages'])],
                ...$this->pastPart($start['past']),
                ...$parts,
                ['type' => 'text', 'text' => 'Guideline version in use: ' . ($current['id'] ?? 'none') . '. The accuracy by version is background only: judge each guideline by its own record.'],
                ...$this->focusPart($focus),
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => 'Propose the changes in the JSON format described. The list holds at most ' . $config->insightsMaxGuidelines . ' guidelines.'],
            ]],
        ];

        $reply = $this->ask($messages);
        $data  = $this->decode($reply);

        if (! is_array($data['changes'] ?? null)) {
            throw new RuntimeException('The AI did not list its changes, so the guidelines were left as they are. Try again, or choose a different model.');
        }

        $additions = array_filter($data['changes'], static fn ($c) => is_array($c) && ($c['action'] ?? '') === 'add');
        [$additions, $refused] = GuidelineUpdater::backed(array_values($additions), $reviews, $config);
        $additions = $this->clean($this->verify($additions, $errors, $config), $config->insightsMinSupport);
        $updated   = GuidelineUpdater::apply($start, $data['changes'], $additions, $records, $config, $hurtIn, $refused);
        $report    = ['range' => $range, 'errors' => $errors, 'versions' => $versions];

        // Nothing to change: no new version, only a note of the check on the current one
        if ($current !== null && $updated['list'] === $current['list']) {
            return $this->unchanged($current, $report, $updated['log'], $reply, count($reviews));
        }

        $list      = $this->clean($updated['list'], 0, max(self::MANUAL_MAX, count($updated['list'])));

        // An empty list is right when the last ones were retired
        if ($list === [] && empty($updated['log']['retired'])) {
            throw new RuntimeException('The AI returned no guidelines that at least ' . $config->insightsMinSupport
                . ' reviews support. Wait for more reviews, or include more of them (an earlier start time).');
        }

        $this->guidelines->insert([
            'guidelines'   => $this->json($list),
            'summary'      => mb_substr(trim(is_scalar($data['summary'] ?? null) ? (string) $data['summary'] : ''), 0, 1000),
            'report'       => $this->json($report + ['changes' => $updated['log']] + ($focus !== [] ? ['focus' => $focus] : [])),
            'review_count' => count($reviews),
            'model'        => mb_substr($reply['model'], 0, 120),
            'tokens'       => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'         => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'created_by'   => $userId,
        ]);

        return $this->current();
    }

    /**
     * The current version after a run that changed nothing: it keeps its guidelines, summary and change list, and gets
     * the new counts plus 'checked' (when, how many reviews, and the suggestions refused).
     */
    private function unchanged(array $current, array $report, array $log, array $reply, int $reviews): array
    {
        $old    = $current['reportData'] ?? [];
        $report = ['checked' => ['at' => date('Y-m-d H:i:s'), 'reviews' => $reviews, 'refused' => $log['refused'] ?? []]]
            + array_intersect_key($old, array_flip(['changes', 'focus', 'range'])) + $report;
        $this->guidelines->update($current['id'], ['report' => $this->json($report)]);

        return [
            'unchanged'    => true,
            'reportData'   => $report,
            'review_count' => $reviews,
            'model'        => $reply['model'],
            'tokens'       => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'         => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
        ] + $current;
    }

    /** Most past guidelines sent with their results. */
    private const PAST_SENT = 60;

    /** Past wordings with a result (cited in a race, or removed by an admin), as a message part. */
    private function pastPart(array $past): array
    {
        $told = array_filter($past, static fn ($g) => ! empty($g['record']['cited']) || isset($g['removed_by_admin']));
        if ($past === []) {
            return [];
        }
        $sent = array_slice(array_values($told), 0, self::PAST_SENT);

        return [['type' => 'text', 'text' => 'Other guidelines of past versions, with their results (not in use; ' . (count($past) - count($sent))
            . " more were never cited, so nothing is known about them):\n" . $this->json($sent)]];
    }

    /** Most reviews the guidelines' track records are counted from. */
    private const TRACK_REVIEWS = 2000;

    /** Every saved version, oldest first, by id: its guidelines and whether an admin edited it by hand. */
    private function versions(): array
    {
        $out = [];
        foreach ($this->guidelines->lists() as $v) {
            $out[$v['id']] = [
                'list'   => array_values(array_filter(json_decode((string) $v['guidelines'], true) ?: [],
                    static fn ($g) => is_array($g) && isset($g['text']) && ($g['applies_to'] ?? '') !== self::REMOVED_SCOPE)),
                'manual' => $v['model'] === null,
                'at'     => $v['created_at'] ?? null,
            ];
        }

        return $out;
    }

    /** The guidelines an update starts from, with their ids and track records, as the AI sees them. */
    private function startText(array $entries, array $records, array $hurtIn, array $lineages): string
    {
        $config = config('Ai');
        $out    = [];
        foreach ($entries as $id => $e) {
            $r        = $records[GuidelineUpdater::key($e['g']['text'])] ?? null;
            $own      = GuidelineUpdater::lineageOf($lineages, $e['g']['text'])['versions'] ?? [];
            $at       = array_search(GuidelineUpdater::key($e['g']['text']), array_column($own, 'key'), true);
            $earlier  = [];
            foreach ($own as $i => $w) {
                if ($i !== $at && $w['record'] !== null) {
                    $earlier[] = ['version' => $i + 1, 'text' => $w['text'], 'score' => $w['score'], 'status' => $w['status']];
                }
            }
            $out[$id] = array_diff_key($e['g'], ['verified' => 0]) + ['version' => (int) $at + 1, 'status' => GuidelineUpdater::status($r, $config), 'score' => GuidelineUpdater::score($r), 'record' => $r ?? 'not used in a reviewed race yet']
                + (isset($hurtIn[GuidelineUpdater::key($e['g']['text'])]) ? ['hurt_in' => $hurtIn[GuidelineUpdater::key($e['g']['text'])]] : [])
                + ($earlier !== [] ? ['earlier_versions' => $earlier] : []);
        }

        return $out === [] ? 'Guidelines in use: (none yet)' : "Guidelines in use (G…) and proven ones from past versions being brought back (P…), with their measured records. "
            . 'attached = reviewed races it was given to; cited = races where the analysis used it; hit_pct = tips that hit when cited, against usual_pct for the same race types; '
            . "helped / hurt = the reviewer's verdicts; score = helped minus hurt; importance = average points (0-10) analyses gave it for the race before rating (scored = in how many), too_high / too_low = times the reviewer said those points were wrong; hurt_in = the reviews below where it hurt; was = earlier wordings:\n" . $this->json($out);
    }

    /**
     * The current guidelines changed as the admin's additional context asks, for the admin to check and save.
     * Reads no reviews and saves nothing.
     *
     * @return array{text: string, summary: string} text = editable lines, as toText() and saveManual() use
     */
    public function draftGuidelines(): array
    {
        $data = $this->draft(<<<'TXT'
            You maintain the house guidelines of an AI racing tips system covering thoroughbred, harness and greyhound racing.
            They are added to the race analysis prompt. The analysis starts from each runner's odds-implied win chance and
            adjusts it for specific evidence, so a guideline says when to move a runner up or down from its market chance.

            Update the current guidelines to take in the admin's additional context and any reference material:
            - Change only what the context calls for. Copy every other guideline word for word.
            - Each guideline is one concrete instruction of at most 400 characters, on one line.
            - Never invent facts or statistics that are not in the material given.

            Reply with ONE JSON object only, no prose, no code fences:
            {"guidelines": [{"text": "one concrete instruction", "applies_to": "all|T|H|G", "distance": "distance band name, or empty"}],
             "summary": "1-3 sentences: what you changed and why"}
            applies_to: all = every race, T = thoroughbred, H = harness, G = greyhound.
            distance: only with a single race type. T short sprint|sprint|middle|staying, H sprint|middle|long, G short|middle|long.
            TXT,
            "Current guidelines:\n" . $this->json($this->current()['list'] ?? []),
            'Write the complete updated list. At most ' . self::MANUAL_MAX . ' guidelines.');

        $list = $this->clean($data['guidelines'] ?? [], 0, self::MANUAL_MAX);
        if ($list === []) {
            throw new RuntimeException('The AI returned no guidelines. Try again, or reword the additional context.');
        }

        // One guideline per line in the edit box
        $list = array_map(static fn ($g) => ['text' => preg_replace('/\s+/u', ' ', $g['text'])] + $g, $list);

        return ['text' => self::toText($list), 'summary' => $this->draftSummary($data)];
    }

    /**
     * This feature's prompt changed as the admin's additional context asks, for the admin to check and save.
     *
     * @return array{text: string, summary: string}
     */
    public function draftPrompt(): array
    {
        $data = $this->draft(<<<'TXT'
            You edit the instructions (prompt) of an AI that audits a racing tips system: it reads post-race reviews and measured
            stats, assesses the system and writes the guidelines used in later race analyses.

            Update the current prompt to take in the admin's additional context and any reference material:
            - Change only what the context calls for. Keep everything else word for word, with the same layout.
            - Write instructions, not a description of the changes. Never invent facts or statistics.
            - Do not describe the reply format: the system adds that itself.

            Reply with ONE JSON object only, no prose, no code fences:
            {"prompt": "the complete updated prompt", "summary": "1-3 sentences: what you changed and why"}
            TXT,
            "Current prompt:\n" . $this->features->settings(self::FEATURE)['prompt'],
            'Write the complete updated prompt.');

        $prompt = is_string($data['prompt'] ?? null) ? trim($data['prompt']) : '';
        if ($prompt === '') {
            throw new RuntimeException('The AI returned no prompt. Try again, or reword the additional context.');
        }

        return ['text' => $prompt, 'summary' => $this->draftSummary($data)];
    }

    /** Asks for a draft: the saved additional context and files go between the current text and the task. */
    private function draft(string $system, string $current, string $task): array
    {
        if ($this->features->settings(self::FEATURE)['context'] === '') {
            throw new InvalidArgumentException('Write some additional context first.');
        }

        return $this->decode($this->ask([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => $current],
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => $task],
            ]],
        ]));
    }

    private function draftSummary(array $data): string
    {
        return mb_substr(trim(is_scalar($data['summary'] ?? null) ? (string) $data['summary'] : ''), 0, 1000);
    }

    /** Most guidelines a hand-edited list may hold (the AI's own limit is Config\Ai::$insightsMaxGuidelines). */
    private const MANUAL_MAX = 40;

    /**
     * Saves a hand-edited list (one guideline per line, optional "[T] ", "[H] ", "[G] " prefix) as a new version.
     * Lines left unchanged keep the review support count the AI gave them.
     */
    public function saveManual(string $text, ?string $userId, ?string $summary = null): array
    {
        $current = $this->current();
        $kept = []; // what an unchanged line keeps from the AI: support, tag, verified
        foreach ($current['list'] ?? [] as $g) {
            $kept[self::scopeLabel($g) . '|' . mb_strtolower($g['text'])] = array_intersect_key($g, array_flip(['tag', 'direction', 'support', 'verified', 'was']));
        }

        $list = [];

        foreach (preg_split('/\R/', $text) as $line) {
            $line  = trim(preg_replace('/^(?:[-*•]|\d+[.)])\s+/u', '', trim($line)) ?? ''); // list markers
            $scope = 'all';
            $band  = '';

            // "[T] …" for one race type, "[T staying] …" for one distance band of it
            if (preg_match('/^\[(all|T|H|G)(?:\s+([a-z][a-z ]*?))?\s*\]\s*(.*)$/i', $line, $m)) {
                $scope = strtolower($m[1]) === 'all' ? 'all' : strtoupper($m[1]);
                $band  = strtolower(trim($m[2] ?? ''));
                $line  = trim($m[3]);
            }

            $g      = ['text' => $line, 'applies_to' => $scope] + ($band !== '' ? ['distance' => $band] : []);
            $list[] = $g + ($kept[self::scopeLabel($g) . '|' . mb_strtolower($line)] ?? []);
        }

        $list   = $this->clean($list, 0, self::MANUAL_MAX);
        $report = $current['reportData'] ?? null;
        unset($report['changes'], $report['checked']); // what the last AI update did does not describe this edit

        $this->guidelines->insert([
            'guidelines'   => $this->json($list),
            'summary'      => $list === [] ? 'Guidelines cleared by hand.' : ($summary ?? 'Edited by hand.'),
            'report'       => $report === null ? null : $this->json($report), // which reviews the last update read
            'review_count' => (int) ($current['review_count'] ?? 0),
            'model'        => null,
            'created_by'   => $userId,
        ]);

        return $this->current();
    }

    /** The list as editable text: one guideline per line, "[T] " for a single race type, "[T staying] " for one distance band. */
    public static function toText(array $list): string
    {
        return implode("\n", array_map(static fn ($g) => ($g['applies_to'] !== 'all' ? '[' . self::scopeLabel($g) . '] ' : '') . $g['text'], $list));
    }

    /** "all", "T" or "T staying": the race type and distance band a guideline is limited to. */
    public static function scopeLabel(array $g): string
    {
        $scope = (string) ($g['applies_to'] ?? 'all');

        return $scope . ($scope !== 'all' && ! empty($g['distance']) ? ' ' . $g['distance'] : '');
    }

    /** For people: "Thoroughbred · staying (1801m+)", or '' for all races. */
    public static function scopeName(array $g): string
    {
        $scope = (string) ($g['applies_to'] ?? 'all');
        if ($scope === 'all' || ! isset(self::SCOPES[$scope])) {
            return '';
        }
        $band = (string) ($g['distance'] ?? '');

        return self::SCOPES[$scope] . ($band !== '' ? ' · ' . (RaceProfiler::bandNames($scope)[$band] ?? $band) : '');
    }

    /** True when guideline $g applies to a race of this type and distance band (full label or short name; '' = unknown). */
    public static function appliesTo(array $g, string $discipline, string $band = ''): bool
    {
        $scope = (string) ($g['applies_to'] ?? 'all');
        if ($scope === 'all') {
            return true;
        }
        if ($scope !== $discipline) {
            return false;
        }

        // A band-limited guideline needs the race's band to be known and the same
        return empty($g['distance']) || ($band !== '' && RaceProfiler::bandKey($band) === $g['distance']);
    }

    /**
     * The guideline block appended to the race analysis prompt, or '' when the feature is off or there is nothing
     * for this race. $discipline is T, H, G or '' (unknown: general ones only); $band the race's distance band.
     */
    public function promptBlock(string $discipline, string $band = ''): string
    {
        $applied = $this->applied($discipline, $band);
        $lines   = array_map(static fn ($ref, $text) => "{$ref}. {$text}", array_keys($applied), $applied);

        return $lines === [] ? '' : "House guidelines learned from reviewing past analyses against results (first score how important "
            . "each is for this race, 0-10, then follow them as far as those points allow; cite one by its id, e.g. G2, where it shaped a rating):\n" . implode("\n", $lines);
    }

    /**
     * The guidelines that reach a race of this type and band, by reference: "G" + position in the current version's
     * full list (so G3 means the same guideline in every race analysed under that version) => text.
     *
     * @return array<string, string>
     */
    public function applied(string $discipline, string $band = ''): array
    {
        if (! $this->features->settings(self::FEATURE)['enabled'] || ($current = $this->current()) === null) {
            return [];
        }

        $out = [];
        foreach ($current['list'] as $i => $g) {
            if (self::appliesTo($g, $discipline, $band)) {
                $out['G' . ($i + 1)] = $g['text'];
            }
        }

        return $out;
    }

    /**
     * The market at analysis time from a saved pre-race snapshot: baseline used, favourite (shortest
     * price) and its odds. Null for analyses saved before snapshots were kept.
     *
     * @return array{baseline: string, favourite: ?string, odds: ?float}|null
     */
    private static function market(?string $preRace): ?array
    {
        $pre = json_decode((string) $preRace, true);
        if (! is_array($pre) || ! isset($pre['runners'])) {
            return null;
        }

        // Every runner at the shortest price is a favourite: joint favourites are common in small fields
        $favs = [];
        $min  = INF;
        foreach ($pre['runners'] as $r) {
            if (empty($r['scr']) && is_numeric($r['odd'] ?? null) && (float) $r['odd'] > 1) {
                $odd = (float) $r['odd'];
                if ($odd < $min - 1e-9) {
                    $min  = $odd;
                    $favs = [(string) $r['n']];
                } elseif (abs($odd - $min) < 1e-9) {
                    $favs[] = (string) $r['n'];
                }
            }
        }

        return ['baseline' => (string) ($pre['baseline'] ?? ''), 'favourite' => $favs[0] ?? null, 'favourites' => $favs, 'odds' => $favs === [] ? null : $min];
    }

    /**
     * Brier scores of one race from its pre-race snapshot: the sum over runners of (chance − won)², for the
     * system's final chances and for the market's. 0 = certain and right; lower is better. Null when the
     * snapshot lacks either chance or the winner is unknown.
     *
     * @return array{final: float, market: float}|null
     */
    private static function errorScores(?string $preRace, string $winner): ?array
    {
        $pre = json_decode((string) $preRace, true);
        if ($winner === '' || ! is_array($pre['runners'] ?? null)) {
            return null;
        }

        $final = $market = 0.0;
        $seen  = false;
        foreach ($pre['runners'] as $r) {
            if (! empty($r['scr'])) {
                continue;
            }
            if (! isset($r['prob'], $r['mkt'])) {
                return null;
            }
            $won     = (string) $r['n'] === $winner ? 1 : 0;
            $seen    = $seen || $won === 1;
            $final  += ($r['prob'] / 100 - $won) ** 2;
            $market += ($r['mkt'] / 100 - $won) ** 2;
        }

        return $seen ? ['final' => $final, 'market' => $market] : null;
    }

    /**
     * Exact performance figures over the reviewed analyses, for the AI and the page: hit rate and pick 1,
     * and against the market — does pick 1 beat backing the favourite, what happened when the AI moved
     * pick 1 off the favourite, and how analyses made without odds did.
     */
    public function stats(array $rows): array
    {
        $n = $hits = $topWon = 0;
        $byType  = [];
        $exotics = HitRule::NO_EXOTICS;
        $m      = ['priced' => 0, 'favWon' => 0, 'p1Won' => 0, 'p1Fav' => 0, 'off' => 0, 'offP1Won' => 0, 'offFavWon' => 0,
            'noOdds' => 0, 'noOddsP1Won' => 0, 'noOddsHits' => 0, 'noSnapshot' => 0, 'value' => 0, 'valueWon' => 0,
            'scored' => 0, 'errFinal' => 0.0, 'errMarket' => 0.0];

        foreach ($rows as $row) {
            $review   = json_decode((string) $row['review'], true) ?: [];
            $analysis = json_decode((string) $row['analysis'], true) ?: [];
            $hit      = self::hit($review, $analysis);
            $won      = ! empty($review['topWon']);
            $n++;
            $hits   += $hit ? 1 : 0;
            $topWon += $won ? 1 : 0;

            $type = self::SCOPES[$row['discipline'] ?? ''] ?? 'Unknown';
            $byType[$type] ??= ['races' => 0, 'hits' => 0, 'pick1_won' => 0, 'quinella_hits' => 0, 'trifecta_hits' => 0, 'trifecta_hits_any_order' => 0];
            $byType[$type]['races']++;
            $byType[$type]['hits']      += $hit ? 1 : 0;
            $byType[$type]['pick1_won'] += $won ? 1 : 0;

            // Would picks 1 and 2 have won the quinella, and picks 1, 2, 3 the trifecta (HitRule::exotics)
            if ($ex = HitRule::rescore($review, $analysis, json_decode((string) ($row['outcome'] ?? ''), true) ?: null)['exotics'] ?? null) {
                HitRule::addExotics($exotics, $ex);
                $byType[$type]['quinella_hits']           += $ex['quinella'] ? 1 : 0;
                $byType[$type]['trifecta_hits']           += $ex['trifecta'] ? 1 : 0;
                $byType[$type]['trifecta_hits_any_order'] += $ex['trifectaBox'] ? 1 : 0;
            }

            $winner = (string) ($review['winner']['number'] ?? '');
            $market = self::market($row['pre_race'] ?? null);

            // Only value tips the system picked from the market (older analyses let the AI name one itself)
            if (($analysis['baseline'] ?? '') === 'market' && ! empty($analysis['value']['number'])) {
                $m['value']++;
                $m['valueWon'] += (string) $analysis['value']['number'] === $winner ? 1 : 0;
            }

            if ($market === null) {
                $m['noSnapshot']++;
            } elseif ($market['baseline'] !== 'market' || $market['favourite'] === null) {
                $m['noOdds']++;
                $m['noOddsP1Won'] += $won ? 1 : 0;
                $m['noOddsHits']  += $hit ? 1 : 0;
            } else {
                $pick1  = (string) ($analysis['picks'][0]['number'] ?? '');
                $favWon = $winner !== '' && in_array($winner, $market['favourites'], true); // a joint favourite winning counts
                $m['priced']++;
                if (($err = self::errorScores($row['pre_race'] ?? null, $winner)) !== null) {
                    $m['scored']++;
                    $m['errFinal']  += $err['final'];
                    $m['errMarket'] += $err['market'];
                }
                $m['p1Won']  += $won ? 1 : 0;
                $m['favWon'] += $favWon ? 1 : 0;
                if (in_array($pick1, $market['favourites'], true)) {
                    $m['p1Fav']++;
                } else {
                    $m['off']++;
                    $m['offP1Won']  += $won ? 1 : 0;
                    $m['offFavWon'] += $favWon ? 1 : 0;
                }
            }
        }

        $pct = static fn ($a, $b) => $b > 0 ? round($a / $b * 100) : null;

        return [
            'analysis' => [
                'reviews'           => $n,
                'hits'              => $hits,
                'hit_rate_pct'      => $pct($hits, $n),
                'top_pick_won'      => $topWon,
                'top_pick_rate_pct' => $pct($topWon, $n),
                'quinella_hits'           => $exotics['quinella'],    // picks 1 and 2 ran first and second, any order
                'trifecta_hits'           => $exotics['trifecta'],    // picks 1, 2, 3 ran 1st, 2nd, 3rd in that order
                'trifecta_hits_any_order' => $exotics['trifectaBox'],
                'by_race_type'      => array_map(static fn ($t) => $t + ['hit_rate_pct' => $pct($t['hits'], $t['races']), 'pick1_rate_pct' => $pct($t['pick1_won'], $t['races'])], $byType),
            ],
            'market' => [
                'races_with_odds'                 => $m['priced'],
                'pick1_won'                       => $m['p1Won'],
                'pick1_rate_pct'                  => $pct($m['p1Won'], $m['priced']),
                'favourite_won'                   => $m['favWon'],
                'favourite_rate_pct'              => $pct($m['favWon'], $m['priced']),
                'pick1_was_favourite'             => $m['p1Fav'],
                'pick1_off_favourite'             => $m['off'],
                'off_favourite_pick1_won'         => $m['offP1Won'],
                'off_favourite_favourite_won'     => $m['offFavWon'],
                'races_without_odds'              => $m['noOdds'],
                'without_odds_pick1_rate_pct'     => $pct($m['noOddsP1Won'], $m['noOdds']),
                'without_odds_hit_rate_pct'       => $pct($m['noOddsHits'], $m['noOdds']),
                'races_before_odds_were_recorded' => $m['noSnapshot'],
                'value_tips'                      => $m['value'],
                'value_won'                       => $m['valueWon'],
                // Brier score per race (lower is better): the final chances against the market's alone
                'error_races'                     => $m['scored'],
                'error_score_final'               => $m['scored'] ? round($m['errFinal'] / $m['scored'], 4) : null,
                'error_score_market'              => $m['scored'] ? round($m['errMarket'] / $m['scored'], 4) : null,
                'error_vs_market_pct'             => $m['scored'] && $m['errMarket'] > 0
                    ? round(($m['errMarket'] - $m['errFinal']) / $m['errMarket'] * 100, 1) : null, // + = better than the market
            ],
        ];
    }

    /**
     * HIT by the current rule (HitRule: the winner is pick 1 or pick 2), worked out again from the
     * pick positions saved on the review, so reviews scored under the old rule (winner named by any tip) count the
     * same way. Falls back to the stored verdict when the analysis or positions are missing.
     */
    public static function hit(array $review, array $analysis): bool
    {
        $review = HitRule::rescore($review, $analysis);

        return isset($review['score']['hit']) ? (bool) $review['score']['hit'] : ($review['verdict'] ?? '') === 'hit';
    }

    /**
     * Error tags over the reviews, counted by the system: per tag the number of reviews showing it (a review counts
     * once per tag), split by direction and race type, most frequent first. Reviews from before tags have none.
     *
     * @return array{reviews: int, tagged_reviews: int, tags: array<string, array{reviews: int, overrated: int, underrated: int, by_type: array<string, int>, by_type_direction: array<string, array<string, int>>, not_an_error?: bool}>}
     */
    public function errorCounts(array $rows): array
    {
        $config = config('Ai');
        $tags   = [];
        $tagged = 0;

        foreach ($rows as $row) {
            $review = json_decode((string) ($row['review'] ?? ''), true) ?: [];
            $errors = array_filter((array) ($review['errors'] ?? []), static fn ($e) => is_array($e) && isset($config->reviewErrorTags[$e['tag'] ?? '']));
            $type   = (string) ($row['discipline'] ?? '');
            $band   = self::bandOf($review) ?: '?'; // '?' = unknown (reviews made before race profiles)
            $seen   = [];

            if (! array_key_exists('errors', $review)) {
                continue; // written before reviews were tagged
            }
            $tagged++;

            foreach ($errors as $e) {
                $tag = $e['tag'];
                $tags[$tag] ??= ['reviews' => 0, 'overrated' => 0, 'underrated' => 0, 'by_type' => [], 'by_type_direction' => [], 'by_band' => []];

                if (! isset($seen[$tag])) {
                    $tags[$tag]['reviews']++;
                    if (isset(self::SCOPES[$type]) && $type !== 'all') {
                        $tags[$tag]['by_type'][$type] = ($tags[$tag]['by_type'][$type] ?? 0) + 1;
                        $tags[$tag]['by_band'][$type][$band]['all'] = ($tags[$tag]['by_band'][$type][$band]['all'] ?? 0) + 1;
                    }
                }
                if (in_array($e['direction'] ?? '', ['overrated', 'underrated'], true) && ! isset($seen[$tag . '|' . $e['direction']])) {
                    $tags[$tag][$e['direction']]++;
                    if (isset(self::SCOPES[$type]) && $type !== 'all') {
                        $tags[$tag]['by_type_direction'][$type][$e['direction']] = ($tags[$tag]['by_type_direction'][$type][$e['direction']] ?? 0) + 1;
                        $tags[$tag]['by_band'][$type][$band][$e['direction']] = ($tags[$tag]['by_band'][$type][$band][$e['direction']] ?? 0) + 1;
                    }
                    $seen[$tag . '|' . $e['direction']] = true;
                }
                $seen[$tag] = true;
            }
        }

        foreach ($config->reviewNonErrorTags as $tag) {
            if (isset($tags[$tag])) {
                $tags[$tag]['not_an_error'] = true;
            }
        }
        uasort($tags, static fn ($a, $b) => $b['reviews'] <=> $a['reviews']);

        return ['reviews' => count($rows), 'tagged_reviews' => $tagged, 'tags' => $tags];
    }

    /**
     * Replaces the AI's support count with the system's own wherever it can: a guideline tied to an error tag, once
     * enough reviews carry tags (Config\Ai::$insightsVerifyFrom), gets the number of tagged reviews showing that tag
     * (in that direction, for that race type) and is marked verified. Guidelines tied to a non-error tag (luck,
     * data_gap) are dropped. Others keep the AI's count, marked unverified.
     */
    public function verify(mixed $list, array $counts, \Config\Ai $config): array
    {
        $out    = [];
        $active = ($counts['tagged_reviews'] ?? 0) >= $config->insightsVerifyFrom;

        foreach ((array) $list as $g) {
            if (! is_array($g)) {
                continue;
            }
            $tag = is_scalar($g['tag'] ?? null) ? strtolower(trim((string) $g['tag'])) : '';

            if (in_array($tag, $config->reviewNonErrorTags, true)) {
                continue;
            }
            if (! isset($config->reviewErrorTags[$tag])) {
                unset($g['tag'], $g['direction']);
                $out[] = ['verified' => false] + $g;

                continue;
            }

            $g['tag'] = $tag;
            $g        = self::narrow($g, $counts);
            if ($active) {
                $g['support']  = $this->support($counts, $tag, (string) ($g['direction'] ?? ''), (string) ($g['applies_to'] ?? 'all'), (string) ($g['distance'] ?? ''));
                $g['verified'] = true;
            } else {
                $g['verified'] = false;
            }
            $out[] = $g;
        }

        return $out;
    }

    /**
     * Limits a tagged guideline to where its reviews came from: "all" becomes the one race type when every tagged review
     * (in its direction) is of that type, and a race type gets a distance band when they are all from one known band.
     * A scope the AI already narrowed is kept.
     */
    public static function narrow(array $g, array $counts): array
    {
        $t = $counts['tags'][$g['tag'] ?? ''] ?? null;
        if ($t === null) {
            return $g;
        }
        $dir = in_array($g['direction'] ?? '', ['overrated', 'underrated'], true) ? $g['direction'] : 'all';

        if (($g['applies_to'] ?? 'all') === 'all') {
            $types = array_keys(array_filter($dir === 'all' ? $t['by_type'] : array_map(static fn ($d) => $d[$dir] ?? 0, $t['by_type_direction']), static fn ($n) => $n > 0));
            if (count($types) !== 1) {
                return $g;
            }
            $g['applies_to'] = (string) $types[0];
        }

        if (empty($g['distance']) && isset($t['by_band'][$g['applies_to']])) {
            $bands = array_keys(array_filter($t['by_band'][$g['applies_to']], static fn ($b) => ($b[$dir] ?? 0) > 0));
            if (count($bands) === 1 && $bands[0] !== '?') {
                $g['distance'] = (string) $bands[0];
            }
        }

        return $g;
    }

    /** The short distance band name of a reviewed race, from the race profile saved with its review; '' when unknown. */
    private static function bandOf(array $review): string
    {
        return RaceProfiler::bandKey((string) ($review['profile']['race']['distance_band'] ?? ''));
    }

    /** Tagged reviews behind a tag: in one direction when given, for one race type unless the scope is all, and one band when given. */
    private function support(array $counts, string $tag, string $direction, string $scope, string $band = ''): int
    {
        $t = $counts['tags'][$tag] ?? null;
        if ($t === null) {
            return 0;
        }

        $directed = in_array($direction, ['overrated', 'underrated'], true);

        if ($band !== '' && isset(self::SCOPES[$scope]) && $scope !== 'all') {
            return (int) ($t['by_band'][$scope][$band][$directed ? $direction : 'all'] ?? 0);
        }

        // A race-type guideline counts only reviews of that type, in its direction when it has one
        if (isset(self::SCOPES[$scope]) && $scope !== 'all') {
            return (int) ($directed ? ($t['by_type_direction'][$scope][$direction] ?? 0) : ($t['by_type'][$scope] ?? 0));
        }

        return $directed ? $t[$direction] : $t['reviews'];
    }

    /**
     * Accuracy of the analyses grouped by the guideline version attached to their prompt (race_analyses.guideline_id),
     * newest version first, "none" last: hit and pick 1 rates, and the error (Brier) score of the final chances
     * against the market's over races with an odds snapshot.
     *
     * @return array<string, array{races: int, hit_rate_pct: ?float, pick1_rate_pct: ?float, error_races: int, error_score_final: ?float, error_score_market: ?float, error_vs_market_pct: ?float}>
     */
    public function versionStats(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $review = json_decode((string) ($row['review'] ?? ''), true) ?: [];
            $id     = (string) ($row['guideline_id'] ?? '') ?: 'none';
            $g      = &$groups[$id];
            $g    ??= ['races' => 0, 'hits' => 0, 'pick1' => 0, 'scored' => 0, 'final' => 0.0, 'market' => 0.0];

            $g['races']++;
            $g['hits']  += self::hit($review, json_decode((string) ($row['analysis'] ?? ''), true) ?: []) ? 1 : 0;
            $g['pick1'] += ! empty($review['topWon']) ? 1 : 0;

            if (($err = self::errorScores($row['pre_race'] ?? null, (string) ($review['winner']['number'] ?? ''))) !== null) {
                $g['scored']++;
                $g['final']  += $err['final'];
                $g['market'] += $err['market'];
            }
            unset($g);
        }

        // ULIDs sort by time: newest version first, analyses without guidelines last
        uksort($groups, static fn ($a, $b) => [$a === 'none', $b] <=> [$b === 'none', $a]);

        $pct = static fn ($a, $b) => $b > 0 ? round($a / $b * 100) : null;

        return array_map(static fn ($g) => [
            'races'               => $g['races'],
            'hit_rate_pct'        => $pct($g['hits'], $g['races']),
            'pick1_rate_pct'      => $pct($g['pick1'], $g['races']),
            'error_races'         => $g['scored'],
            'error_score_final'   => $g['scored'] ? round($g['final'] / $g['scored'], 4) : null,
            'error_score_market'  => $g['scored'] ? round($g['market'] / $g['scored'], 4) : null,
            'error_vs_market_pct' => $g['scored'] && $g['market'] > 0 ? round(($g['market'] - $g['final']) / $g['market'] * 100, 1) : null,
        ], $groups);
    }

    /**
     * Live figures for the admin page, from every review (not only those the last report read): accuracy per
     * guideline version, with when and how each version was made, and the error tag counts.
     *
     * @return array{versions: list<array>, errors: array, lineages: list<array>, references: list<array>, learning: array}|null null when it can't be read (e.g. migrations not run yet)
     */
    public function liveReport(int $limit = 2000): ?array
    {
        try {
            $rows = $this->analyses->reviewed($limit);
        } catch (\Throwable $e) {
            log_message('error', 'AI review report could not be read: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }

        $saved = [];
        foreach ($this->guidelines->select('id, created_at, model')->findAll() as $v) {
            $saved[$v['id']] = $v;
        }

        $current   = $this->current();
        $currentId = $current['id'] ?? null;
        $versions  = [];
        foreach ($this->versionStats($rows) as $id => $stats) {
            $versions[] = ['id' => (string) $id, 'created_at' => $saved[$id]['created_at'] ?? null, 'model' => $saved[$id]['model'] ?? null,
                'current' => $id === $currentId] + $stats;
        }

        // Every guideline ever used, with the record, score and status of each of its versions
        $lists    = $this->versions();
        $lineages = GuidelineUpdater::lineages($lists, GuidelineUpdater::records($rows, $lists), config('Ai'));

        return ['versions' => $versions, 'errors' => $this->errorCounts($rows), 'lineages' => $lineages] + AnalysisStats::citations($rows);
    }

    /** The guideline version id attached to race analyses now, or null (feature off, or no guidelines yet). */
    public function currentId(): ?string
    {
        return $this->features->settings(self::FEATURE)['enabled'] ? ($this->current()['id'] ?? null) : null;
    }

    /** The recurring recommendations the review trigger found, as a message part (none when $focus is empty). */
    private function focusPart(array $focus): array
    {
        if ($focus === []) {
            return [];
        }

        $tags  = config('Ai')->reviewErrorTags;
        $lines = array_map(static fn ($t, $n) => "- {$t} ({$n} reviews): the analysis " . ($tags[$t] ?? $t), array_keys($focus), $focus);

        return [['type' => 'text', 'text' => "Why this update runs: since the current guidelines were saved, these kinds of recommendation came up again and again "
            . "(categorised by a decision model, counted by the system):\n" . implode("\n", $lines)
            . "\nThe current guidelines did not stop these mistakes. For each, refine the guideline that covers it if that one is failing, else add one tagged with that category, using the reviews"
            . " to say exactly when to adjust a runner and in which direction, or explain in \"summary\" why the reviews do not support one."]];
    }

    /** Changes whenever the guidelines in use change (for the analysis cache key). */
    public function fingerprint(): string
    {
        return $this->features->settings(self::FEATURE)['enabled'] ? (string) ($this->current()['id'] ?? '') : 'off';
    }

    /** What the model needs from one review, kept small. */
    private function compact(array $row): array
    {
        $r   = json_decode((string) $row['review'], true) ?: [];
        $a   = json_decode((string) ($row['analysis'] ?? ''), true) ?: [];
        $mkt = self::market($row['pre_race'] ?? null);
        $pos = $r['positions'] ?? [];
        $tip = static fn ($x, $label) => ! empty($x['number'])
            ? "{$label} #{$x['number']} {$x['name']}" . (isset($x['win_chance']) && $x['win_chance'] !== '' ? " ({$x['win_chance']})" : '')
                . ' → ' . (isset($pos[$x['number']]) && $pos[$x['number']] ? 'finished ' . $pos[$x['number']] : 'unplaced')
            : null;

        return array_filter([
            'race'            => $row['race_title'],
            'type'            => self::SCOPES[$row['discipline'] ?? ''] ?? null,
            'distance_band'   => self::bandOf($r) ?: null,
            'start'           => $r['profile']['race']['start'] ?? null,
            'date'            => $row['race_date'],
            'analysis_model'  => $row['model'] ?? null,
            'winner'          => isset($r['winner']['number']) ? "#{$r['winner']['number']} " . ($r['winner']['name'] ?? '') . (isset($r['winner']['odds']) ? " (odds {$r['winner']['odds']})" : '') : null,
            'tips'            => array_values(array_filter([
                ...array_map(static fn ($p, $i) => $tip($p, 'pick ' . ($i + 1)), $a['picks'] ?? [], array_keys($a['picks'] ?? [])),
                $tip($a['value'] ?? null, 'value'),
                $tip($a['roughie'] ?? null, 'roughie'),
            ])),
            'market'          => match (true) {
                $mkt === null                                                  => null, // analysed before odds were recorded
                $mkt['baseline'] !== 'market' || $mkt['favourite'] === null => 'no odds at analysis time: tips were the AI\'s own estimate',
                default => (count($mkt['favourites']) > 1 ? 'joint favourites #' . implode(', #', $mkt['favourites']) : "favourite #{$mkt['favourite']}")
                    . " at \${$mkt['odds']}; pick 1 " . (in_array((string) ($a['picks'][0]['number'] ?? ''), $mkt['favourites'], true) ? 'was' : 'was not') . ' the favourite',
            },
            'verdict'         => isset($r['verdict']) ? (self::hit($r, $a) ? 'hit' : 'miss') : null,
            'caught_by'       => $r['caughtBy'] ?? null,
            'summary'         => $r['summary'] ?? null,
            'went_wrong'      => $r['went_wrong'] ?? null,
            'winner_missed'   => $r['winner_missed'] ?? null,
            'recommendations' => $r['recommendations'] ?? null,
            'lessons'         => $r['lessons'] ?? null,
            'errors'          => array_map(static fn ($e) => trim($e['tag'] . ' ' . $e['direction'] . ($e['runner'] !== '' ? " #{$e['runner']}" : '') . ($e['note'] !== '' ? ": {$e['note']}" : '')),
                array_filter((array) ($r['errors'] ?? []), 'is_array')) ?: null,
            'guideline_version' => $row['guideline_id'] ?? null,
            // importance points (0-10) the analysis gave each guideline before rating, and whether the reviewer agreed
            'guideline_scores'  => array_map(static function ($g) use ($r) {
                $check = array_column((array) ($r['guideline_scores_check'] ?? []), null, 'ref')[$g['ref']] ?? null;

                return "{$g['ref']} (" . mb_substr($g['text'], 0, 80) . ') ' . ($g['points'] === null ? 'not scored' : "{$g['points']}/10") . ($g['used'] ? ', used' : ', not used')
                    . ($check !== null && $check['verdict'] !== 'right' ? '; reviewer: ' . str_replace('_', ' ', $check['verdict']) . ($check['note'] !== '' ? ", {$check['note']}" : '') : '');
            }, array_values((array) ($a['guideline_scores'] ?? []))) ?: null,
            // what the reviewer said each cited guideline / case note did in this race
            'references_check'  => array_map(static fn ($c) => trim("{$c['ref']} ({$c['kind']}: " . mb_substr($c['text'], 0, 120) . ") {$c['verdict']}"
                . ($c['note'] !== '' ? ": {$c['note']}" : '')), array_filter((array) ($r['references_check'] ?? []), 'is_array')) ?: null,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * Plain-text guidelines with a known scope, no duplicates, capped. With $minSupport (AI-written lists), a
     * guideline must say how many reviews support it, and fewer than $minSupport drops it; the count is kept.
     * $max defaults to Config\Ai::$insightsMaxGuidelines (the AI's limit); hand-edited lists pass their own.
     */
    public function clean(mixed $list, int $minSupport = 0, ?int $max = null): array
    {
        $max ??= config('Ai')->insightsMaxGuidelines;
        $tags  = config('Ai')->reviewErrorTags;
        $out   = [];
        $seen = [];

        foreach ((array) $list as $g) {
            $text    = is_array($g) && is_scalar($g['text'] ?? null) ? mb_substr(trim((string) $g['text']), 0, 400) : '';
            $scope   = is_array($g) && is_scalar($g['applies_to'] ?? null) ? (string) $g['applies_to'] : 'all';
            $support = is_array($g) && is_numeric($g['support'] ?? null) ? max(0, (int) $g['support']) : null;
            $key     = mb_strtolower($text);

            if ($text === '' || isset($seen[$key]) || $scope === self::REMOVED_SCOPE
                || ($minSupport > 0 && ($support ?? 0) < $minSupport)) {
                continue;
            }

            $tag  = is_array($g) && is_scalar($g['tag'] ?? null) && isset($tags[(string) $g['tag']]) ? (string) $g['tag'] : null;
            $dir  = $tag !== null && in_array($g['direction'] ?? '', ['overrated', 'underrated'], true) ? $g['direction'] : null;

            // A distance band only with one race type, by its short name ("staying (1801m+)" is accepted as "staying")
            $scope = isset(self::SCOPES[$scope]) ? $scope : 'all';
            $band  = is_array($g) && is_scalar($g['distance'] ?? null) ? strtolower(RaceProfiler::bandKey(trim((string) $g['distance']))) : '';
            $band  = $scope !== 'all' && isset(RaceProfiler::bandNames($scope)[$band]) ? $band : '';

            $seen[$key] = true;
            $out[]      = ['text' => $text, 'applies_to' => $scope] + ($band !== '' ? ['distance' => $band] : [])
                + ($tag !== null ? ['tag' => $tag] : []) + ($dir !== null ? ['direction' => $dir] : [])
                + ($support !== null ? ['support' => $support] : [])
                + (isset($g['verified']) ? ['verified' => (bool) $g['verified']] : [])
                + (! empty($g['was']) && is_array($g['was']) ? ['was' => array_values(array_filter($g['was'], 'is_string'))] : []); // earlier wordings

            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /** Same reasoning-effort cap as race analysis (Config\Ai::$raceAnalysisReasoning) so thinking leaves room for the answer. */
    private function options(int $maxTokens): array
    {
        $options = ['temperature' => 0.2, 'max_tokens' => $maxTokens];
        $effort  = config('Ai')->raceAnalysisReasoning;

        if (in_array($effort, ['low', 'medium', 'high'], true)) {
            $options['reasoning'] = ['effort' => $effort];
        }

        return $options;
    }

    /** One chat request; reasoning ("thinking") models can spend the whole allowance before answering: retry once with double. */
    private function ask(array $messages): array
    {
        $max   = config('Ai')->insightsMaxTokens;
        $reply = $this->ai->chat(self::FEATURE, $messages, $this->options($max));

        if ($reply['finish'] === 'length' && $this->extract($reply['content']) === null) {
            log_message('warning', 'AI review insights: {model} hit the output limit; retrying with a larger allowance.', ['model' => $reply['model']]);
            $reply = $this->ai->chat(self::FEATURE, $messages, $this->options($max * 2));
        }

        return $reply;
    }

    /** LLMs sometimes wrap JSON in prose or fences: take the first { to the last }. */
    private function extract(string $content): ?array
    {
        $start = strpos($content, '{');
        $end   = strrpos($content, '}');
        $data  = ($start !== false && $end > $start) ? json_decode(substr($content, $start, $end - $start + 1), true) : null;

        return is_array($data) ? $data : null;
    }

    private function decode(array $reply): array
    {
        $data = $this->extract($reply['content']);

        if ($data === null) {
            log_message('error', 'AI review insights: unreadable reply from {model} (finish: {finish}, content {len} chars, reasoning {rlen} chars).', [
                'model' => $reply['model'], 'finish' => $reply['finish'] ?: '?', 'len' => strlen($reply['content']), 'rlen' => strlen($reply['reasoning']),
            ]);

            throw new RuntimeException($reply['finish'] === 'length'
                ? "The AI ({$reply['model']}) ran out of reply space before finishing its answer, even after a retry with more room. Choose a non-reasoning model for \"Guidelines\" under System → AI → Model per feature."
                : 'The AI reply could not be read. Try again, or choose a different model.');
        }

        return $data;
    }
}
