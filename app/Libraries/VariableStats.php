<?php

namespace App\Libraries;

use App\Models\RaceFactModel;

/**
 * What the market did not see: for every variable, how often the runners that had it won, against how often their odds
 * said they would (MarketOdds::fairChances(), so long prices are judged fairly). A gap is only worth using when it is too big for luck, and with this many variables counted at once
 * some look good by luck alone, so a verdict asks for a lot:
 *   proven     PatternStats::verdict(): 100+ runners, 3+ standard errors, the same way in the earlier and later races
 *   promising  MIN_PROMISING+ runners, 2+ standard errors, the same way in both halves
 *   none / few the odds had it about right / too few runners to say
 */
class VariableStats
{
    public const MIN_PROMISING = 50;
    public const MIN_Z         = 2.0;

    private const CACHE_KEY = 'variable_stats_';
    private const CACHE_TTL = 3600;

    /**
     * @param list<array> $rows RaceFactModel::settled(): race_id, race_date, discipline, facts, outcome
     *
     * @return array{races: array<string, int>, variables: array<string, array<string, array>>} by race type
     *         ('' = all); variables: also by variable key
     */
    public static function build(array $rows): array
    {
        $races = [];
        foreach ($rows as $row) {
            $race = self::race($row);
            if ($race !== null) {
                $races[] = $race;
            }
        }

        $sum   = [];
        $count = ['' => 0];
        $half  = intdiv(count($races), 2);
        foreach ($races as $i => $race) {
            $count['']++;
            $count[$race['type']] = ($count[$race['type']] ?? 0) + 1;
            foreach ($race['runners'] as $r) {
                foreach ($r['has'] as $key) {
                    foreach (['', $race['type']] as $type) {
                        $s = &$sum[$type][$key];
                        $s ??= ['runners' => 0, 'wins' => 0.0, 'expected' => 0.0, 'var' => 0.0, 'back' => 0.0, 'halves' => [0.0, 0.0]];
                        $s['runners']++;
                        $s['wins']     += $r['won'];
                        $s['expected'] += $r['p'];
                        $s['var']      += $r['p'] * (1 - $r['p']);
                        $s['back']     += $r['won'] * $r['odds'];
                        $s['halves'][$i < $half ? 0 : 1] += $r['won'] - $r['p'];
                        unset($s);
                    }
                }
            }
        }

        $out = [];
        foreach ($sum as $type => $keys) {
            foreach ($keys as $key => $s) {
                $z = $s['var'] > 0 ? ($s['wins'] - $s['expected']) / sqrt($s['var']) : 0.0;
                $out[$type][$key] = [
                    'runners' => $s['runners'], 'wins' => round($s['wins'], 1), 'expected' => round($s['expected'], 1),
                    'rate' => round($s['wins'] / $s['runners'] * 100, 1), 'expectedRate' => round($s['expected'] / $s['runners'] * 100, 1),
                    'gap' => round(($s['wins'] - $s['expected']) / $s['runners'] * 100, 1),
                    'return' => round(($s['back'] / $s['runners'] - 1) * 100), 'z' => round($z, 1),
                    'verdict' => self::verdict($s['runners'], $z, $s['halves']),
                ];
            }
        }

        return ['races' => $count, 'variables' => $out];
    }

    public static function verdict(int $runners, float $z, array $halves): string
    {
        if (PatternStats::verdict($runners, $z, $halves) === 'proven') {
            return 'proven';
        }
        if ($runners < self::MIN_PROMISING) {
            return 'few';
        }

        return abs($z) >= self::MIN_Z && $halves[0] * $z > 0 && $halves[1] * $z > 0 ? 'promising' : 'none';
    }

    /** build() over every kept race, remembered for an hour (cleared when facts are added by the command). */
    public static function all(): array
    {
        $stats = cache(self::CACHE_KEY . 'all');
        if (! is_array($stats)) {
            $stats = self::build((new RaceFactModel())->settled());
            cache()->save(self::CACHE_KEY . 'all', $stats, self::CACHE_TTL);
        }

        return $stats;
    }

    public static function clearCache(): void
    {
        cache()->delete(self::CACHE_KEY . 'all');
    }

    /** One race: every runner that started, with its chance by the odds, whether it won, and its variables. Null without a winner or a usable market. */
    private static function race(array $row): ?array
    {
        $facts = json_decode((string) $row['facts'], true) ?: [];
        $ran   = [];
        foreach ((array) (json_decode((string) $row['outcome'], true)['runners'] ?? []) as $r) {
            if (isset($r['n']) && empty($r['scr'])) {
                $ran[(string) $r['n']] = (int) ($r['pos'] ?? 0);
            }
        }
        $winners = count(array_keys($ran, 1, true));
        $field   = array_filter($facts['runners'] ?? [], static fn ($r) => isset($ran[(string) ($r['number'] ?? '')])); // scratched since: bets are refunded
        $market  = MarketOdds::fairChances(array_map(static fn ($r) => ['scratched' => false] + $r, $field));
        if ($market === null || $winners === 0) {
            return null;
        }

        $has     = VariableCatalog::forField($facts);
        $odds    = array_column($field, 'odds', 'number');
        $runners = [];
        foreach ($market as $n => $p) {
            // A dead heat is shared, so every race still has one winner
            $runners[$n] = ['p' => $p, 'odds' => (float) $odds[$n], 'won' => $ran[$n] === 1 ? 1 / $winners : 0, 'has' => $has[$n] ?? []];
        }

        return ['type' => (string) $row['discipline'], 'runners' => $runners];
    }
}
