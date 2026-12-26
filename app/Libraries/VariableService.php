<?php

namespace App\Libraries;

/**
 * The variables as the race analysis uses them: which are switched on (Racing → Variables), the text that gives them to
 * the AI with their record against the odds, and which ones it says it used on a runner.
 */
class VariableService
{
    /** Most points one runner may be moved for a promising variable; a proven one may use the full adjustment. */
    public const PROMISING_MAX = 2;

    /** Fewest settled uses before the AI's own use of a variable is judged. */
    public const MIN_USES = 30;

    private string $path;

    public function __construct(?string $path = null)
    {
        helper('secure_file');
        $this->path = $path ?? WRITEPATH . 'ai-variables.json';
    }

    /** @return array{enabled: bool, off: list<string>} */
    public function settings(): array
    {
        $saved = json_file_read($this->path);

        return ['enabled' => (bool) ($saved['enabled'] ?? true),
            'off' => array_values(array_intersect((array) ($saved['off'] ?? []), array_keys(VariableCatalog::ALL)))];
    }

    /** @param list<string> $on variable keys switched on; the others are switched off */
    public function save(bool $enabled, array $on): void
    {
        json_file_write($this->path, ['enabled' => $enabled, 'off' => array_values(array_diff(array_keys(VariableCatalog::ALL), $on)), 'updatedAt' => date('Y-m-d H:i:s')]);
    }

    /** Changes when the settings do: an analysis made with other variables is not reused from the cache. */
    public function fingerprint(): string
    {
        return md5(json_encode($this->settings()));
    }

    /**
     * What the analysis gets for one race: the variables of each runner, and the text that explains them.
     *
     * @param array $stats VariableStats::all()
     *
     * @return array{runners: array<string, list<string>>, text: string} empty when switched off or none applies
     */
    public function forRace(array $race, bool $noOdds, array $stats): array
    {
        $none     = ['runners' => [], 'text' => ''];
        $settings = $this->settings();
        if (! $settings['enabled']) {
            return $none;
        }

        $runners = array_filter(array_map(static fn ($keys) => array_values(array_filter($keys,
            static fn ($k) => ! in_array($k, $settings['off'], true) && ! ($noOdds && VariableCatalog::needsOdds($k)))), VariableCatalog::forField($race)));
        $present = array_unique(array_merge(...array_values($runners) ?: [[]]));
        if ($present === []) {
            return $none;
        }

        $type  = (string) ($race['discipline'] ?? '');
        $lines = [];
        foreach (array_intersect_key(VariableCatalog::ALL, array_flip($present)) as $key => [, , $meaning]) {
            $lines[] = "- {$key}: {$meaning}." . ($noOdds ? '' : ' ' . self::record($stats['variables'][$type][$key] ?? null));
        }

        return ['runners' => $runners, 'text' => "Variables: signs worked out from the race data above, always against this field. Each runner's \"variables\" lists the ones it has; one not listed was "
            . "checked and does not apply, or the data for it is missing.\n" . implode("\n", $lines) . "\n" . ($noOdds ? self::HOW_NO_ODDS : self::HOW)
            . "\nAdd to every entry of \"ratings\": \"variables\": [\"key\"] = the variables of that runner that decided its rating, only from its own list; empty when none did."];
    }

    private const HOW = <<<'TXT'
        How to use them. The aim is to find what the market did not see, and the market already knows most of these signs. Go through the variables of every
        runner before you rate it, also of the runners outside the first 3 prices. The record says how often runners like this won over past races, against how
        often their odds said they would:
        - PROVEN: the market has been wrong about this. Move the runner in that direction.
        - PROMISING: may still be luck. At most 2 points for it.
        - no mark: the market had it about right, or there are too few races. No reason to move a runner on its own, however good it sounds; it may only
          support evidence of another kind that the price clearly does not show (e.g. a comment about bad luck last start).
        Several variables that say the same thing (e.g. last_win and in_form) are one piece of evidence, not two.
        TXT;

    private const HOW_NO_ODDS = 'How to use them: go through the variables of every runner before you give its chance, and weigh the good and the bad ones against each other. '
        . 'Several that say the same thing (e.g. last_win and in_form) are one piece of evidence, not two.';

    /** A variable's record in one line for the prompt. */
    public static function record(?array $r): string
    {
        if ($r === null || $r['verdict'] === 'few') {
            return 'Too few past races.';
        }
        $mark = match ($r['verdict']) {
            'proven'    => 'PROVEN, move ' . ($r['gap'] > 0 ? 'up' : 'down') . ': ',
            'promising' => 'PROMISING, ' . ($r['gap'] > 0 ? 'up' : 'down') . ': ',
            default     => '',
        };

        return "{$mark}{$r['runners']} runners won {$r['rate']}%, their odds said {$r['expectedRate']}%.";
    }

    /**
     * The variables the AI says decided each rating: runner number => keys, only those the runner has.
     *
     * @param array<string, list<string>> $runners forRace()['runners']
     *
     * @return array<string, list<string>>
     */
    public static function used(array $data, array $runners): array
    {
        $used = [];
        foreach ((array) ($data['ratings'] ?? []) as $x) {
            $n = is_array($x) && is_scalar($x['number'] ?? null) ? (string) $x['number'] : '';
            if (isset($runners[$n]) && ! isset($used[$n]) && is_array($x['variables'] ?? null)) {
                $used[$n] = array_values(array_intersect($runners[$n], array_filter($x['variables'], 'is_string')));
            }
        }

        return array_filter($used);
    }

    /** The analysis with "variables" (what the AI used, by runner) and the labels of each pick's own variables, for the form guide. */
    public static function apply(array $analysis, array $runners, array $used): array
    {
        foreach ($analysis['picks'] as &$p) {
            $n              = (string) $p['number'];
            $p['variables'] = array_map(static fn ($k) => ['label' => VariableCatalog::ALL[$k][1], 'used' => in_array($k, $used[$n] ?? [], true)], $runners[$n] ?? []);
        }
        unset($p);

        return $analysis + ['variables' => (object) $used];
    }

    /**
     * How the AI's own use of the variables went: over its settled analyses, the runners it moved up or down naming a
     * variable, and how many won against what the odds said. Shows whether it uses them well.
     *
     * @param list<array> $rows settled analyses (RaceAnalysisModel::settledFor())
     *
     * @return array{analyses: list<array>, moves: list<array{key: string, side: string, runners: int, won: int, expected: float}>}
     */
    public static function aiUse(array $rows): array
    {
        $with = $moves = [];
        foreach ($rows as $row) {
            $a = json_decode((string) $row['analysis'], true) ?: [];
            if (! isset($a['variables'])) {
                continue;
            }
            $with[] = $row;
            $pos    = [];
            foreach ((array) (json_decode((string) $row['outcome'], true)['runners'] ?? []) as $r) {
                if (empty($r['scr'])) {
                    $pos[(string) $r['n']] = (int) ($r['pos'] ?? 0);
                }
            }
            if (! in_array(1, $pos, true)) {
                continue;
            }
            foreach ((array) (json_decode((string) $row['pre_race'], true)['runners'] ?? []) as $r) {
                $n = (string) ($r['n'] ?? '');
                if (! isset($pos[$n], $r['mkt']) || empty($r['adj'])) {
                    continue;
                }
                foreach ($a['variables'][$n] ?? [] as $key) {
                    $side = $r['adj'] > 0 ? 'up' : 'down';
                    $m    = &$moves[$key . '|' . $side];
                    $m  ??= ['key' => $key, 'side' => $side, 'runners' => 0, 'won' => 0, 'expected' => 0.0];
                    $m['runners']++;
                    $m['won']      += $pos[$n] === 1 ? 1 : 0;
                    $m['expected'] += $r['mkt'] / 100;
                    unset($m);
                }
            }
        }
        usort($moves, static fn ($a, $b) => $b['runners'] <=> $a['runners']);

        return ['analyses' => $with, 'moves' => $moves];
    }
}
