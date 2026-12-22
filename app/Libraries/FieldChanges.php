<?php

namespace App\Libraries;

/**
 * Scratchings (and reinstatements) after an AI race analysis was made.
 *
 * The field the analysis saw is in its pre_race snapshot; the feed has the field now. The differences are kept in the
 * analysis itself under "scratchings", so the page can warn about them and the post-race review can judge them:
 *
 *   {number, name, change: scratched|reinstated, role, effects: [], noted_at, included}
 *
 * included = a re-run has since taken the change into account; false = the analysis was made without knowing it.
 */
class FieldChanges
{
    public const KEY = 'scratchings';

    /** Numbers of the scratched runners in a race from the feed, or in a pre_race snapshot (n / scr). @return list<string> */
    public static function scratched(array $runners): array
    {
        $out = [];
        foreach ($runners as $r) {
            if (is_array($r) && (! empty($r['scratched']) || ! empty($r['scr']))) {
                $out[] = (string) ($r['number'] ?? $r['n'] ?? '');
            }
        }
        sort($out);

        return $out;
    }

    /**
     * What changed between the analysis's snapshot and the race now. Runners the snapshot does not know are left out,
     * and without a snapshot (older analyses) nothing can be said.
     *
     * @return list<array{number: string, name: string, change: string, role: string, effects: list<string>}>
     */
    public static function between(?array $preRace, array $race, array $analysis): array
    {
        $then = [];
        foreach ((array) ($preRace['runners'] ?? []) as $s) {
            if (is_array($s) && isset($s['n'])) {
                $then[(string) $s['n']] = ! empty($s['scr']);
            }
        }

        $out = [];
        foreach ($race['runners'] ?? [] as $r) {
            $n   = (string) ($r['number'] ?? '');
            $now = ! empty($r['scratched']);
            if (! isset($then[$n]) || $then[$n] === $now) {
                continue;
            }
            $out[] = [
                'number'  => $n,
                'name'    => (string) ($r['name'] ?? ''),
                'change'  => $now ? 'scratched' : 'reinstated',
                'role'    => self::role($n, $analysis),
                'effects' => $now ? self::effects($n, $race) : [],
            ];
        }

        return $out;
    }

    /**
     * The analysis's log brought up to date with $changes (from between()). Entries a re-run already included stay;
     * the others are replaced by what is true now, keeping when each was first noted.
     */
    public static function log(array $log, array $changes, ?string $now = null): array
    {
        $kept = $noted = [];
        foreach ($log as $e) {
            if (! is_array($e)) {
                continue;
            }
            if (! empty($e['included'])) {
                $kept[] = $e;
            } else {
                $noted[$e['number'] . '|' . $e['change']] = $e;
            }
        }

        foreach ($changes as $c) {
            // as first recorded, so checking again changes nothing
            $kept[] = $noted[$c['number'] . '|' . $c['change']] ?? $c + ['noted_at' => $now ?? date('c'), 'included' => false];
        }

        return $kept;
    }

    /**
     * The log for a new analysis replacing a saved one: what the old one had, plus what changed between the two,
     * all included now.
     */
    public static function carryOver(array $old, ?array $oldPreRace, ?array $newPreRace, ?string $now = null): array
    {
        $race = ['runners' => array_map(static fn ($s) => [
            'number' => $s['n'] ?? '', 'name' => $s['nm'] ?? '', 'scratched' => ! empty($s['scr']),
        ], array_filter((array) ($newPreRace['runners'] ?? []), 'is_array'))];

        return array_map(static fn ($e) => ['included' => true] + $e,
            self::log((array) ($old[self::KEY] ?? []), self::between($oldPreRace, $race, $old), $now));
    }

    /** Changes the analysis was made without knowing. */
    public static function pending(array $analysis): array
    {
        return array_values(array_filter((array) ($analysis[self::KEY] ?? []), static fn ($e) => is_array($e) && empty($e['included'])));
    }

    /** The log in plain words for the post-race reviewer, or ''. */
    public static function reviewNote(array $analysis): string
    {
        $line = static fn ($e) => '- #' . $e['number'] . ' ' . $e['name'] . ' ' . $e['change']
            . ($e['role'] !== '' ? " (it was {$e['role']})" : '') . '.' . ($e['effects'] !== [] ? ' ' . implode(' ', $e['effects']) : '');
        $log  = array_filter((array) ($analysis[self::KEY] ?? []), 'is_array');
        $late = self::pending($analysis);
        $in   = array_filter($log, static fn ($e) => ! empty($e['included']));

        $out = [];
        if ($late !== []) {
            $out[] = "The field changed AFTER this analysis was made, and it did not know:\n" . implode("\n", array_map($line, $late))
                . "\nThe pre-race data above shows the field as the analysis saw it. Do not count not knowing this as a reasoning mistake; say in the"
                . ' summary whether the change mattered to the result (a tip that did not run, room or pace it changed) and whether a re-run could have helped.';
        }
        if ($in !== []) {
            $out[] = "The analysis was re-run after these changes to the field, so it did know them (roles are from the analysis before):\n"
                . implode("\n", array_map($line, $in)) . "\nSay whether it weighed them well.";
        }

        return implode("\n\n", $out);
    }

    /** What the analysis had the runner as: "pick 1", "the value bet", "the roughie"; '' when not tipped. */
    private static function role(string $n, array $analysis): string
    {
        $roles = [];
        foreach ((array) ($analysis['picks'] ?? []) as $i => $p) {
            if ((string) ($p['number'] ?? '') === $n) {
                $roles[] = 'pick ' . ($i + 1);
            }
        }
        foreach (['value' => 'the value bet', 'roughie' => 'the roughie'] as $key => $label) {
            if ((string) ($analysis[$key]['number'] ?? '') === $n) {
                $roles[] = $label;
            }
        }

        return implode(' and ', $roles);
    }

    /** Greyhounds that gained room from this runner's empty box ("#3 Name: Box 2 on its inside … is empty …"). */
    private static function effects(string $n, array $race): array
    {
        $before = $race;
        foreach ($before['runners'] as &$r) {
            if ((string) ($r['number'] ?? '') === $n) {
                $r['scratched'] = false;
            }
        }
        unset($r);

        $was   = RaceAnalysisService::drawSpace($before);
        $names = array_column($race['runners'], 'name', 'number');
        $out   = [];
        foreach (RaceAnalysisService::drawSpace($race) as $number => $note) {
            if (($was[$number] ?? '') !== $note) {
                $out[] = "#{$number} " . ($names[$number] ?? '') . ': ' . $note;
            }
        }

        return $out;
    }
}
