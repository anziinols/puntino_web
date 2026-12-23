<?php

namespace App\Libraries;

use App\Models\ChecklistScoreModel;
use App\Models\ChecklistVersionModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * Conditional checklist experiment (Racing → Checklist; System → AI → Checklist builder).
 *
 * A checklist is a versioned list of items, each a question about a runner with fixed point levels and an optional
 * condition. The system checks race-fact conditions (track, distance band, surface, start type) itself; an item can
 * also depend on another item's score ("if CL1 scored 2 or more"). The AI (feature checklist_scoring) only picks a
 * point level per runner and item, in two passes: base items, then dependent items for the runners that qualify.
 * The system adds the totals. Scorings are saved with the market and, once known, the result, so the builder
 * (feature checklist_builder) can see which items pick winners and draft the next version.
 *
 * Isolated on purpose: nothing here feeds the race analysis, tips, reviews or guidelines. The builder does read them
 * (ChecklistEvidence), one way only.
 */
class ChecklistService
{
    public const BUILDER = 'checklist_builder';
    public const SCORING = 'checklist_scoring';
    public const SOURCE  = 'ladbrokes';

    public const MAX_ITEMS  = 25;
    public const MAX_POINTS = 10;
    public const SURFACES   = ['turf', 'dirt', 'synthetic'];
    public const SCOPES     = ['all' => 'All races', 'T' => 'Thoroughbred', 'H' => 'Harness', 'G' => 'Greyhound'];

    /** Race facts a condition may test, in the order they are described. */
    private const FACTS = ['track' => 'track', 'distance' => 'distance', 'surface' => 'surface', 'start' => 'start'];

    private const SCORING_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {"scores": [{"item": "CL1", "runner": "4", "points": 2, "reason": "at most 15 words quoting the evidence"}]}
        One entry for every item and runner listed under "score_runners", and no others. "points" must be one of that item's
        level points. When the data shows no evidence for a higher level, give the lowest level.
        TXT;

    private const BUILDER_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {"items": [{"id": "CL1", "question": "one question about a runner", "applies_to": "all|T|H|G",
                    "levels": [{"points": 0, "label": "no evidence"}, {"points": 2, "label": "..."}],
                    "when": {"track": ["soft", "heavy"]},
                    "basis": "the evidence for this item, with its figures"}],
         "summary": "1-3 sentences: what changed and why"}
        - id: CL1, CL2… Keep the id of an item you keep; give new items new ids. At most {max} items.
        - applies_to: all = every race, T = thoroughbred, H = harness, G = greyhound.
        - levels: 2 to 5, each with whole-number points from 0 to {points} and a label precise enough that two people
          would give the same level. The lowest level is the no-evidence answer.
        - when: leave it out for an item that always applies. Otherwise any of:
          "track": track condition words, e.g. good, soft, heavy, firm (thoroughbred), fast, sloppy, muddy (USA);
          "distance": distance bands: T short sprint|sprint|middle|staying, H sprint|middle|long, G short|middle|long;
          "surface": turf|dirt|synthetic; "start": mobile|standing (harness);
          "item" with "min": only for runners that scored at least "min" points on that item. It must be listed earlier
          and have no "item" condition of its own.
          An item whose race-fact condition cannot be checked (the race's fact is unknown) is skipped for that race.
        - basis: at most 200 characters naming the measured signal, guideline or item result behind the item, quoting figures you
          were given. Write "review notes only" when no figure supports it. Never make up a figure.
        - Every item must be answerable from the form guide data alone.
        TXT;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?ChecklistVersionModel $versions = null,
        private ?ChecklistScoreModel $scores = null,
        private ?RacingFeeds $feeds = null,
        private ?ChecklistEvidence $evidence = null, // made when a draft needs it
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->versions ??= new ChecklistVersionModel();
        $this->scores   ??= new ChecklistScoreModel();
        $this->feeds    ??= new RacingFeeds();
    }

    // ---------------- Checklist versions ----------------

    /** The checklist in use: the version row plus its decoded items, or null when there is none yet. */
    public function current(): ?array
    {
        $row = $this->versions->current();

        return $row === null ? null : ['list' => json_decode((string) $row['items'], true) ?: []] + $row;
    }

    /** Why scoring cannot run now, or null when it can. */
    public function unavailableReason(): ?string
    {
        try {
            $hasChecklist = $this->versions->current() !== null;
        } catch (\Throwable $e) {
            return 'The checklist tables are missing: an admin needs to run the database migrations.';
        }

        return match (true) {
            ! $this->features->settings(self::SCORING)['enabled']      => 'Checklist scoring is switched off. An admin can turn it on under System → AI.',
            ! service('openRouterKey')->exists()                       => 'AI is not set up yet: an admin needs to save an OpenRouter API key under System → AI.',
            service('aiSettings')->modelFor(self::SCORING) === null    => 'No model is chosen for Checklist scoring yet. An admin can pick one under System → AI.',
            ! $hasChecklist                                            => 'There is no checklist yet. An admin can draft one under System → AI → Checklist builder.',
            default                                                    => null,
        };
    }

    /** Saves a checklist (JSON: a list of items, or {"items": [...]}) as a new version. Throws on the first problem found. */
    public function saveVersion(string $json, ?string $userId, ?string $summary = null, ?string $model = null): array
    {
        $data = json_decode($json, true);
        if (! is_array($data)) {
            throw new InvalidArgumentException('The checklist is not valid JSON: ' . json_last_error_msg() . '.');
        }
        $items = $this->normalise(array_is_list($data) ? $data : ($data['items'] ?? null), true);
        if ($items === []) {
            throw new InvalidArgumentException('The checklist has no items.');
        }

        $this->versions->insert([
            'items'      => self::json($items),
            'summary'    => mb_substr(trim((string) $summary), 0, 1000) ?: null,
            'model'      => $model !== null ? mb_substr($model, 0, 120) : null,
            'created_by' => $userId ?: null,
        ]);

        return $this->current();
    }

    /**
     * Checks and tidies checklist items. Strict (hand-saved): the first problem throws. Lenient (AI drafts): bad items
     * and bad conditions are dropped, missing ids filled in.
     */
    public function normalise(mixed $items, bool $strict): array
    {
        if (! is_array($items)) {
            if ($strict) {
                throw new InvalidArgumentException('The checklist must be a list of items.');
            }

            return [];
        }

        $out  = [];
        $fail = static function (string $msg) use ($strict): void {
            if ($strict) {
                throw new InvalidArgumentException($msg);
            }
        };
        $next = 1;

        foreach (array_values($items) as $pos => $item) {
            $label = 'Item ' . ($pos + 1);
            if (! is_array($item)) {
                $fail("{$label} is not an object.");

                continue;
            }

            $id = strtoupper(trim(is_scalar($item['id'] ?? null) ? (string) $item['id'] : ''));
            if (! preg_match('/^CL\d{1,2}$/', $id) || isset($out[$id])) {
                $fail("{$label}: the id must be CL1, CL2 … and unique" . ($id !== '' ? " (got {$id})" : '') . '.');
                do {
                    $id = 'CL' . $next++;
                } while (isset($out[$id]));
            }
            $label = $id;

            $question = trim(is_scalar($item['question'] ?? null) ? (string) $item['question'] : '');
            if ($question === '' || mb_strlen($question) > 300) {
                $fail("{$label}: the question must be 1 to 300 characters.");

                continue;
            }

            $scope = is_scalar($item['applies_to'] ?? null) ? (string) $item['applies_to'] : 'all';
            $scope = $scope === 'all' ? 'all' : strtoupper($scope);
            if (! isset(self::SCOPES[$scope])) {
                $fail("{$label}: applies_to must be all, T, H or G.");
                $scope = 'all';
            }

            $levels = [];
            foreach ((array) ($item['levels'] ?? []) as $l) {
                $points = is_array($l) && is_numeric($l['points'] ?? null) ? (int) $l['points'] : -1;
                $text   = is_array($l) && is_scalar($l['label'] ?? null) ? trim((string) $l['label']) : '';
                if ($points < 0 || $points > self::MAX_POINTS || $text === '' || mb_strlen($text) > 150 || isset($levels[$points])) {
                    $fail("{$label}: each level needs unique whole points from 0 to " . self::MAX_POINTS . ' and a label of 1 to 150 characters.');

                    continue;
                }
                $levels[$points] = ['points' => $points, 'label' => $text];
            }
            ksort($levels);
            if (count($levels) < 2 || count($levels) > 6) {
                $fail("{$label}: give 2 to 6 levels.");

                continue;
            }

            $basis = trim(is_scalar($item['basis'] ?? null) ? (string) $item['basis'] : '');
            if (mb_strlen($basis) > 400) {
                $fail("{$label}: the basis must be at most 400 characters.");
                $basis = mb_substr($basis, 0, 399) . '…';
            }

            $when = $this->normaliseWhen($item['when'] ?? null, $scope, $out, $label, $fail);
            $out[$id] = ['id' => $id, 'question' => $question, 'applies_to' => $scope, 'levels' => array_values($levels)]
                + ($when !== [] ? ['when' => $when] : []) + ($basis !== '' ? ['basis' => $basis] : []);

            if (count($out) >= self::MAX_ITEMS) {
                break;
            }
        }

        return array_values($out);
    }

    private function normaliseWhen(mixed $when, string $scope, array $earlier, string $label, callable $fail): array
    {
        if ($when === null || $when === []) {
            return [];
        }
        if (! is_array($when)) {
            $fail("{$label}: \"when\" must be an object.");

            return [];
        }

        $out = [];
        foreach ($when as $key => $value) {
            if (isset(self::FACTS[$key])) {
                $list = array_values(array_unique(array_filter(array_map(
                    static fn ($v) => is_scalar($v) ? strtolower(trim((string) $v)) : '',
                    is_array($value) ? $value : [$value],
                ))));
                $bad = match ($key) {
                    'surface'  => array_diff($list, self::SURFACES),
                    'distance' => array_diff($list, self::bandNames($scope)),
                    default    => array_filter($list, static fn ($v) => ! preg_match('/^[a-z][a-z -]{0,29}$/', $v)),
                };
                if ($bad !== []) {
                    $fail("{$label}: unknown {$key} value(s): " . implode(', ', $bad) . '.');
                    $list = array_values(array_diff($list, $bad));
                }
                if ($list !== []) {
                    $out[$key] = $list;
                }
            } elseif ($key === 'item') {
                $ref = strtoupper(trim(is_scalar($value) ? (string) $value : ''));
                $min = is_numeric($when['min'] ?? null) ? (int) $when['min'] : 0;
                $max = isset($earlier[$ref]) ? max(array_column($earlier[$ref]['levels'], 'points')) : 0;
                if (! isset($earlier[$ref]) || isset($earlier[$ref]['when']['item'])) {
                    $fail("{$label}: \"item\" must name an item listed earlier that has no item condition of its own.");
                } elseif ($min < 1 || $min > $max) {
                    $fail("{$label}: \"min\" must be from 1 to {$ref}'s highest points ({$max}).");
                } else {
                    $out['item'] = $ref;
                    $out['min']  = $min;
                }
            } elseif ($key !== 'min') {
                $fail("{$label}: unknown condition \"{$key}\" (use track, distance, surface, start, item and min).");
            }
        }

        return $out;
    }

    /** Distance band short names for a scope (all three race types for "all"). */
    private static function bandNames(string $scope): array
    {
        $types = $scope === 'all' ? ['T', 'H', 'G'] : [$scope];

        return array_merge(...array_map(static fn ($t) => array_keys(RaceProfiler::bandNames($t)), $types));
    }

    /** The condition in words, e.g. "if track is soft or heavy, and CL1 scored 2+"; '' for none. */
    public static function describe(array $item): string
    {
        $w     = $item['when'] ?? [];
        $parts = [];
        foreach (self::FACTS as $key => $name) {
            if (! empty($w[$key])) {
                $parts[] = "{$name} is " . implode(' or ', $w[$key]);
            }
        }
        if (! empty($w['item'])) {
            $parts[] = "{$w['item']} scored {$w['min']}+";
        }

        return $parts === [] ? '' : 'if ' . implode(', and ', $parts);
    }

    // ---------------- Race facts and conditions ----------------

    /** What the conditions are checked against: race type, track condition word, distance band, surface, start type. */
    public static function facts(array $race): array
    {
        $key     = RaceProfiler::preRaceKey($race);
        $surface = $start = '';
        foreach ($race['info'] ?? [] as $line) {
            if (preg_match('/^Surface:\s*(turf|dirt|synthetic)$/i', (string) $line, $m)) {
                $surface = strtolower($m[1]); // "dirt or turf (…)" at a mixed venue stays unknown
            } elseif (preg_match('/^Start:\s*(.+)$/i', (string) $line, $m)) {
                $start = strtolower(trim($m[1]));
            }
        }

        return [
            'discipline' => (string) $key['discipline'],
            'track'      => (string) $key['track'],
            'distance'   => RaceProfiler::bandKey((string) $key['distance_band']),
            'surface'    => $surface,
            'start'      => $start,
        ];
    }

    /** Null when the item's race type and race-fact conditions hold for this race, otherwise why not. */
    public static function skipReason(array $item, array $facts): ?string
    {
        if ($item['applies_to'] !== 'all' && $item['applies_to'] !== $facts['discipline']) {
            return self::SCOPES[$item['applies_to']] . ' races only';
        }
        foreach (self::FACTS as $key => $name) {
            $want = $item['when'][$key] ?? [];
            if ($want === []) {
                continue;
            }
            $have = $facts[$key];
            if ($have === '') {
                return "the race's {$name} is not known";
            }
            // The start type is matched on a word ("mobile" matches "Mobile start"); the rest exactly
            $ok = $key === 'start' ? array_filter($want, static fn ($v) => str_contains($have, $v)) !== [] : in_array($have, $want, true);
            if (! $ok) {
                return "{$name} is {$have}";
            }
        }

        return null;
    }

    // ---------------- Scoring ----------------

    /**
     * One saved scoring of the race for the page: run $runId, or the newest when it is '' or not one of this race's.
     * 'runs' lists every scoring of the race, newest first. Null when the race has not been scored.
     */
    public function saved(string $raceId, string $runId = ''): ?array
    {
        $rows = $this->scores->runs(self::SOURCE, $raceId);
        if ($rows === []) {
            return null;
        }

        $current = $this->current();
        $numbers = array_flip(array_column($this->versions->allItems(), 'id'));
        $runs    = [];
        foreach ($rows as $i => $row) {
            $runs[] = self::runSummary($row, $i + 1, ($numbers[$row['version_id']] ?? 0) + 1);
        }
        $at = array_search($runId, array_column($rows, 'id'), true);
        $at = $at === false ? count($rows) - 1 : $at;

        return ['run' => $at + 1, 'runs' => array_reverse($runs), 'checklist' => $runs[$at]['checklist']] + $this->present($rows[$at], $current);
    }

    /** One line of the run list: when, by whom, with which checklist and model, the top runner(s) and whether one won. */
    private static function runSummary(array $row, int $number, int $checklist): array
    {
        $totals    = json_decode((string) $row['totals'], true) ?: [];
        $positions = json_decode((string) $row['positions'], true) ?: [];
        $best      = $totals === [] ? 0 : max(array_column($totals, 'points'));
        $top       = $best > 0 ? array_map('strval', array_keys(array_filter($totals, static fn ($t) => $t['points'] === $best))) : [];

        return [
            'id'         => $row['id'],
            'number'     => $number,
            'scoredAt'   => (string) $row['created_at'],
            'by'         => (string) (($row['created_by_name'] ?? '') ?: ($row['created_by_username'] ?? '')),
            'checklist'  => $checklist,
            'model'      => (string) $row['model'],
            'cost'       => $row['cost'] !== null ? (float) $row['cost'] : null,
            'afterStart' => (bool) $row['after_start'],
            'top'        => $top,
            'points'     => $best,
            'won'        => $positions === [] || $top === [] ? null : array_filter($top, static fn ($n) => (int) ($positions[$n] ?? 0) === 1) !== [],
        ];
    }

    /**
     * Scores every runner of a race against the current checklist and saves it as a new run; earlier runs are kept.
     * Returns the new run as saved() does.
     */
    public function score(string $raceId, ?string $userId): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raceId)) {
            throw new InvalidArgumentException('Unknown race.');
        }
        if (($reason = $this->unavailableReason()) !== null) {
            throw new InvalidArgumentException($reason);
        }

        $checklist = $this->current();
        $race      = $this->feeds->ladbrokesRace($raceId)['race'] ?? null;
        $field     = array_values(array_map(static fn ($r) => (string) $r['number'], array_filter($race['runners'] ?? [], static fn ($r) => empty($r['scratched']) && isset($r['number']))));
        if ($field === []) {
            throw new InvalidArgumentException('The race has no runners to score.');
        }

        $facts   = self::facts($race);
        $applied = array_values(array_filter($checklist['list'], static fn ($i) => self::skipReason($i, $facts) === null));
        if ($applied === []) {
            throw new InvalidArgumentException('No checklist item applies to this race.');
        }

        $context = (new RaceAnalysisService($this->ai, $this->features, $this->feeds))->raceContext($race);
        $base    = array_values(array_filter($applied, static fn ($i) => empty($i['when']['item'])));
        $usage   = ['tokens' => 0, 'cost' => null, 'model' => ''];
        $scores  = $base === [] ? [] : $this->ask($context, $base, array_fill_keys(array_column($base, 'id'), $field), $usage);

        // Pass two: dependent items, only for the runners whose earlier item reached the minimum
        $byRunner  = self::byRunner($scores);
        $dependent = [];
        foreach ($applied as $item) {
            if (! empty($item['when']['item'])) {
                $dependent[$item['id']] = array_values(array_filter($field, static fn ($n) => ($byRunner[$n][$item['when']['item']]['points'] ?? -1) >= $item['when']['min']));
            }
        }
        $dependent = array_filter($dependent);
        if ($dependent !== []) {
            $items  = array_values(array_filter($applied, static fn ($i) => isset($dependent[$i['id']])));
            $scores = array_merge($scores, $this->ask($context, $items, $dependent, $usage));
        }

        $market    = MarketOdds::chances($race['runners']);
        $positions = [];
        foreach ($race['runners'] as $r) {
            if (! empty($r['position']) && isset($r['number'])) {
                $positions[(string) $r['number']] = (int) $r['position'];
            }
        }
        $start = isset($race['start']) ? strtotime((string) $race['start']) : false;

        $row = [
            'source'      => self::SOURCE,
            'race_id'     => $raceId,
            'race_title'  => mb_substr((string) ($race['title'] ?? ''), 0, 200),
            'meeting'     => mb_substr((string) ($race['meeting'] ?? ''), 0, 120),
            'discipline'  => $facts['discipline'] ?: null,
            'race_start'  => $start ? gmdate('Y-m-d H:i:s', $start) : null,
            'version_id'  => $checklist['id'],
            'facts'       => self::json($facts),
            'applied'     => self::json(array_column($applied, 'id')),
            'scores'      => self::json($scores),
            'totals'      => self::json(self::totals($applied, $scores, $field)),
            'market'      => $market === null ? null : self::json(array_map(static fn ($p) => round($p * 100, 1), $market)),
            'positions'   => $positions === [] ? null : self::json($positions),
            'after_start' => $start && $start <= time() ? 1 : 0,
            'model'       => mb_substr($usage['model'], 0, 120),
            'tokens'      => $usage['tokens'],
            'cost'        => $usage['cost'],
            'created_by'  => $userId ?: null,
        ];

        $this->scores->insert($row);

        return $this->saved($raceId);
    }

    /**
     * One scoring request: the race, the items with the runners to score on each, the saved context. Returns the valid
     * scores only: an item and runner that were asked for, at one of the item's levels, first answer kept.
     *
     * @param array<string, list<string>> $runners item id => runner numbers
     */
    private function ask(array $context, array $items, array $runners, array &$usage): array
    {
        $settings = $this->features->settings(self::SCORING);
        $asked    = array_map(static fn ($i) => array_intersect_key($i, array_flip(['id', 'question', 'levels'])) + ['score_runners' => $runners[$i['id']]], $items);

        $messages = [
            ['role' => 'system', 'content' => $settings['prompt'] . "\n\n" . self::SCORING_FORMAT],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => "Race data (Ladbrokes), as shown on the form guide:\n" . self::json($context)],
                ['type' => 'text', 'text' => "Checklist items to score:\n" . self::json($asked)],
                ...$this->features->contextParts(self::SCORING),
                ['type' => 'text', 'text' => 'Score each listed runner on each item in the JSON format described.'],
            ]],
        ];

        $data = $this->chat(self::SCORING, $messages, $usage);

        $levels = [];
        foreach ($items as $i) {
            $levels[$i['id']] = array_column($i['levels'], 'points');
        }
        $out  = [];
        $seen = [];
        foreach ((array) ($data['scores'] ?? []) as $s) {
            $item   = is_array($s) && is_scalar($s['item'] ?? null) ? strtoupper(trim((string) $s['item'])) : '';
            $runner = is_array($s) && is_scalar($s['runner'] ?? null) ? ltrim(trim((string) $s['runner']), '#') : '';
            $points = is_array($s) && is_numeric($s['points'] ?? null) ? (int) $s['points'] : -1;
            if (! isset($levels[$item]) || ! in_array($runner, $runners[$item], true) || ! in_array($points, $levels[$item], true) || isset($seen[$item . '|' . $runner])) {
                continue;
            }
            $seen[$item . '|' . $runner] = true;
            $out[] = ['item' => $item, 'runner' => $runner, 'points' => $points,
                'reason' => mb_substr(trim(is_scalar($s['reason'] ?? null) ? (string) $s['reason'] : ''), 0, 200)];
        }

        if ($out === []) {
            throw new RuntimeException('The AI returned no usable scores. Try again, or choose a different model for Checklist scoring.');
        }

        return $out;
    }

    /** runner => item => score row. */
    private static function byRunner(array $scores): array
    {
        $out = [];
        foreach ($scores as $s) {
            $out[$s['runner']][$s['item']] = $s;
        }

        return $out;
    }

    /**
     * Per runner: points scored, the most it could have scored (every base item, plus the dependent items it
     * qualified for) and its rank by points (runners level on points share a rank).
     *
     * @return array<string, array{points: int, max: int, rank: int}>
     */
    public static function totals(array $applied, array $scores, array $field): array
    {
        $by  = self::byRunner($scores);
        $out = [];
        foreach ($field as $n) {
            $points = $max = 0;
            foreach ($applied as $item) {
                $dep = $item['when']['item'] ?? null;
                if ($dep !== null && ($by[$n][$dep]['points'] ?? -1) < $item['when']['min']) {
                    continue; // did not qualify for this item
                }
                $max    += max(array_column($item['levels'], 'points'));
                $points += $by[$n][$item['id']]['points'] ?? 0;
            }
            $out[$n] = ['points' => $points, 'max' => $max];
        }

        $all = array_column($out, 'points');
        foreach ($out as $n => $t) {
            $out[$n]['rank'] = 1 + count(array_filter($all, static fn ($p) => $p > $t['points']));
        }

        return $out;
    }

    /** A saved row in the page's shape: items used (with their conditions in words), scores by runner, totals. */
    private function present(array $row, ?array $current): array
    {
        $version = $row['version_id'] === ($current['id'] ?? null) ? $current : $this->versions->find($row['version_id']);
        $list    = $version !== null ? (array) ($version['list'] ?? json_decode((string) $version['items'], true)) : [];
        $applied = json_decode((string) $row['applied'], true) ?: [];
        $facts   = json_decode((string) $row['facts'], true) ?: [];
        $items   = $skipped = [];
        foreach ($list as $item) {
            $item['condition'] = self::describe($item);
            if (in_array($item['id'], $applied, true)) {
                $items[] = $item;
            } else {
                $skipped[] = $item + ['skip' => $facts !== [] ? (self::skipReason($item, $facts) ?? 'not used') : 'not used'];
            }
        }

        return [
            'id'        => $row['id'],
            'items'     => $items,
            'skipped'   => $skipped,
            'facts'     => $facts,
            'scores'    => self::byRunner(json_decode((string) $row['scores'], true) ?: []),
            'totals'    => json_decode((string) $row['totals'], true) ?: [],
            'market'    => json_decode((string) $row['market'], true) ?: [],
            'model'     => (string) $row['model'],
            'tokens'    => (int) $row['tokens'],
            'cost'      => $row['cost'] !== null ? (float) $row['cost'] : null,
            'scoredAt'  => (string) $row['created_at'],
            'afterStart' => (bool) $row['after_start'],
            'version'   => ['id' => $row['version_id'], 'created_at' => $version['created_at'] ?? null, 'current' => $row['version_id'] === ($current['id'] ?? null)],
        ];
    }

    // ---------------- Results and measurement ----------------

    /**
     * Looks up the result of scored races that have had time to finish (up to $limit, oldest first) and stores the
     * finishing positions. A race with no result three days after its start is closed with an empty result.
     *
     * @return int races whose result was stored
     */
    public function collectResults(int $limit = 20): int
    {
        $done = 0;
        foreach ($this->scores->awaitingResult(30, $limit) as $row) {
            try {
                $race = $this->feeds->ladbrokesRace($row['race_id'])['race'] ?? [];
            } catch (\Throwable $e) {
                log_message('warning', 'Checklist: result of {race} could not be read: {msg}', ['race' => $row['race_id'], 'msg' => $e->getMessage()]);

                continue;
            }
            $positions = [];
            foreach ($race['runners'] ?? [] as $r) {
                if (! empty($r['position']) && isset($r['number'])) {
                    $positions[(string) $r['number']] = (int) $r['position'];
                }
            }
            if ($positions !== [] && in_array(1, $positions, true)) {
                $this->scores->saveResult($row['race_id'], self::json($positions));
                $done++;
            } elseif (strtotime($row['race_start'] . ' UTC') < time() - 3 * 86400) {
                $this->scores->saveResult($row['race_id'], '{}'); // no result to be had: stop asking
            }
        }

        return $done;
    }

    /**
     * How the checklist did over resulted races, worked out by the system. Per item (matched by question, so an item
     * keeps its record when its id changes): for each point level, runners scored, winners, and the winners the
     * market expected (the sum of their odds-implied chances). Overall: how often the top checklist runner won,
     * against the favourite. A race scored several times counts once: its newest run made before the start, or else its
     * newest run. Items only an earlier run asked about are counted from that run.
     *
     * @param list<array>|null $rows checklist_scores rows (default: the newest 500 resulted ones)
     */
    public function measure(?array $rows = null): array
    {
        $rows ??= $this->scores->resulted(500);
        usort($rows, static fn ($a, $b) => [(int) $a['after_start'], $b['id']] <=> [(int) $b['after_start'], $a['id']]);
        $seen = $asked = [];
        $items = [];
        $races = $topWon = $topRaces = $favWon = $favRaces = 0;
        $questions = [];
        foreach ($this->versions->allItems() as $v) {
            foreach (json_decode((string) $v['items'], true) ?: [] as $i) {
                $questions[$v['id']][$i['id']] = $i['question'];
            }
        }

        foreach ($rows as $row) {
            $positions = json_decode((string) $row['positions'], true) ?: [];
            $winners   = array_map('strval', array_keys(array_filter($positions, static fn ($p) => (int) $p === 1)));
            if ($winners === []) {
                continue;
            }
            $race   = $row['race_id'];
            $first  = ! isset($seen[$race]); // the run that counts for the race as a whole
            $seen[$race] = true;
            $races += $first ? 1 : 0;
            $market = json_decode((string) $row['market'], true) ?: [];
            $totals = json_decode((string) $row['totals'], true) ?: [];

            // The checklist's top runner(s) and the favourite(s): a winner among joint tops counts as a win
            if ($first && $totals !== []) {
                $best = max(array_column($totals, 'points'));
                $top  = array_map('strval', array_keys(array_filter($totals, static fn ($t) => $t['points'] === $best)));
                $topRaces++;
                $topWon += array_intersect($top, $winners) !== [] ? 1 : 0;
            }
            if ($first && $market !== []) {
                $fav = array_map('strval', array_keys($market, max($market)));
                $favRaces++;
                $favWon += array_intersect($fav, $winners) !== [] ? 1 : 0;
            }

            foreach (json_decode((string) $row['scores'], true) ?: [] as $s) {
                $q   = $questions[$row['version_id']][$s['item']] ?? $s['item'];
                $key = mb_strtolower($q);
                if (($asked[$race][$key] ??= $row['id']) !== $row['id']) {
                    continue; // a better run of this race already answered it
                }
                $items[$key] ??= ['question' => $q, 'ids' => [], 'levels' => []];
                $items[$key]['ids'][$s['item']] = true;
                $lv = &$items[$key]['levels'][$s['points']];
                $lv ??= ['runners' => 0, 'wins' => 0, 'expected' => 0.0, 'priced' => 0];
                $lv['runners']++;
                $lv['wins'] += in_array((string) $s['runner'], $winners, true) ? 1 : 0;
                if (isset($market[$s['runner']])) {
                    $lv['priced']++;
                    $lv['expected'] += $market[$s['runner']] / 100;
                }
                unset($lv);
            }
        }

        foreach ($items as &$i) {
            ksort($i['levels']);
            $i['ids'] = array_keys($i['ids']);
            foreach ($i['levels'] as &$lv) {
                $lv['expected'] = round($lv['expected'], 2);
            }
            unset($lv);
        }
        unset($i);

        $pct = static fn ($a, $b) => $b > 0 ? (int) round($a / $b * 100) : null;

        return [
            'races'          => $races,
            'top_won_pct'    => $pct($topWon, $topRaces),
            'top_won'        => $topWon,
            'favourite_pct'  => $pct($favWon, $favRaces),
            'favourite_won'  => $favWon,
            'favourite_races' => $favRaces,
            'items'          => array_values($items),
        ];
    }

    // ---------------- Builder ----------------

    /**
     * A new checklist drafted by the builder AI from all race and guideline data (ChecklistEvidence), the current
     * checklist with its measured results, and the admin's additional context, for the admin to check and save. Saves nothing.
     *
     * @return array{text: string, items: list<array>, summary: string, model: string, tokens: int, cost: ?float, used: array}
     */
    public function draft(): array
    {
        if (! $this->features->settings(self::BUILDER)['enabled']) {
            throw new RuntimeException('The Checklist builder is switched off. Turn it on in the settings below.');
        }

        $this->collectResults(50);
        $evidence = ($this->evidence ??= new ChecklistEvidence())->collect();
        $current  = $this->current();
        $settings = $this->features->settings(self::BUILDER);
        $format   = str_replace(['{max}', '{points}'], [(string) self::MAX_ITEMS, (string) self::MAX_POINTS], self::BUILDER_FORMAT);
        $usage    = ['tokens' => 0, 'cost' => null, 'model' => ''];

        $data = $this->chat(self::BUILDER, [
            ['role' => 'system', 'content' => $settings['prompt'] . "\n\n" . $format],
            ['role' => 'user', 'content' => [
                ...$evidence['parts'],
                ['type' => 'text', 'text' => "Current checklist:\n" . ($current ? self::json($current['list']) : '(none yet: write a first one)')],
                ['type' => 'text', 'text' => "How the current checklist's items did, over the races scored with it (exact, worked out by the system). Per item and point level: runners scored, "
                    . "how many won, and how many the market expected to win (the sum of their odds-implied chances). A level whose runners win clearly "
                    . "more often than expected picks winners the market misses; one that wins no more often adds nothing. Small samples move a lot.\n"
                    . self::json($this->measure())],
                ...$this->features->contextParts(self::BUILDER),
                ['type' => 'text', 'text' => 'Write the complete updated checklist in the JSON format described.'],
            ]],
        ], $usage, 2);

        $items = $this->normalise($data['items'] ?? null, false);
        if ($items === []) {
            throw new RuntimeException('The AI returned no usable checklist items. Try again, or choose a different model for the Checklist builder.');
        }

        return [
            'text'    => self::json($items),
            'items'   => $items,
            'summary' => mb_substr(trim(is_scalar($data['summary'] ?? null) ? (string) $data['summary'] : ''), 0, 1000),
            'model'   => $usage['model'],
            'tokens'  => $usage['tokens'],
            'cost'    => $usage['cost'],
            'used'    => $evidence['used'],
        ];
    }

    /** What the builder's admin card shows. Null when the tables are missing. */
    public function adminData(): ?array
    {
        try {
            $this->collectResults(10);

            return [
                'current' => $this->current(),
                'history' => $this->versions->history(10),
                'measure' => $this->measure(),
                'scored'  => $this->scores->countRaces(),
                'evidence' => ($this->evidence ??= new ChecklistEvidence())->counts(),
            ];
        } catch (\Throwable $e) {
            log_message('error', 'Checklist admin data failed: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }
    }

    /** A small example for an empty editor: an item that always applies, a race-fact condition and an item condition. */
    public static function example(): string
    {
        return json_encode([
            ['id' => 'CL1', 'question' => 'Did the runner win or place at its last start?', 'applies_to' => 'all',
                'levels' => [['points' => 0, 'label' => 'unplaced, or no last start'], ['points' => 1, 'label' => 'placed 2nd or 3rd'], ['points' => 2, 'label' => 'won']]],
            ['id' => 'CL2', 'question' => 'Has the runner won on a wet track?', 'applies_to' => 'T', 'when' => ['track' => ['soft', 'heavy']],
                'levels' => [['points' => 0, 'label' => 'no wet-track win in the data'], ['points' => 2, 'label' => 'one wet-track win'], ['points' => 3, 'label' => 'two or more']]],
            ['id' => 'CL3', 'question' => 'Is the runner also firming in the market?', 'applies_to' => 'all', 'when' => ['item' => 'CL1', 'min' => 1],
                'levels' => [['points' => 0, 'label' => 'steady or drifting'], ['points' => 1, 'label' => 'firmed']]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    // ---------------- Helpers ----------------

    /** One chat request, decoded as JSON; reasoning models that run out of room get one retry with $retryFactor× the allowance. */
    private function chat(string $feature, array $messages, array &$usage, int $retryFactor = 2): array
    {
        $max   = config('Ai')->checklistMaxTokens;
        $reply = $this->ai->chat($feature, $messages, $this->options($max));
        if ($reply['finish'] === 'length' && self::extract($reply['content']) === null) {
            $reply = $this->ai->chat($feature, $messages, $this->options($max * $retryFactor));
        }

        $usage['model']   = $reply['model'];
        $usage['tokens'] += (int) ($reply['usage']['total_tokens'] ?? 0);
        if (isset($reply['usage']['cost'])) {
            $usage['cost'] = ($usage['cost'] ?? 0) + (float) $reply['usage']['cost'];
        }

        $data = self::extract($reply['content']);
        if ($data === null) {
            log_message('error', 'Checklist: unreadable reply from {model} (finish: {finish}).', ['model' => $reply['model'], 'finish' => $reply['finish'] ?: '?']);

            throw new RuntimeException($reply['finish'] === 'length'
                ? "The AI ({$reply['model']}) ran out of reply space, even after a retry with more room. Choose a non-reasoning model under System → AI → Model per feature."
                : 'The AI reply could not be read. Try again, or choose a different model.');
        }

        return $data;
    }

    private function options(int $maxTokens): array
    {
        $options = ['temperature' => 0.1, 'max_tokens' => $maxTokens];
        $effort  = config('Ai')->raceAnalysisReasoning;
        if (in_array($effort, ['low', 'medium', 'high'], true)) {
            $options['reasoning'] = ['effort' => $effort];
        }

        return $options;
    }

    private static function extract(string $content): ?array
    {
        $start = strpos($content, '{');
        $end   = strrpos($content, '}');
        $data  = ($start !== false && $end > $start) ? json_decode(substr($content, $start, $end - $start + 1), true) : null;

        return is_array($data) ? $data : null;
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
