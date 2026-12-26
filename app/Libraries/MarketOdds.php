<?php

namespace App\Libraries;

/**
 * The betting market as a probability baseline: each runner's win chance implied by its decimal
 * odds, with the bookmaker's margin (overround) removed so the chances sum to 1.
 */
final class MarketOdds
{
    /**
     * Win chance per runner number (fractions summing to 1), or null when fewer than 75% of the
     * runners left in the race have a price, so the market would not mean much.
     *
     * @param list<array{number?: mixed, odds?: mixed, scratched?: mixed}> $runners
     *
     * @return array<string, float>|null
     */
    public static function chances(array $runners): ?array
    {
        $field = $implied = [];

        foreach ($runners as $r) {
            if (! empty($r['scratched']) || ! isset($r['number'])) {
                continue;
            }
            $field[] = $r['number'];
            $odds    = self::odds($r['odds'] ?? null);
            if ($odds !== null) {
                $implied[(string) $r['number']] = 1 / $odds;
            }
        }

        if ($field === [] || count($implied) < 0.75 * count($field)) {
            return null;
        }

        $book = array_sum($implied);

        return array_map(static fn ($v) => $v / $book, $implied);
    }

    /**
     * chances() with more of the margin taken off the long prices, where bookmakers put more of it: every implied chance is
     * raised to the one power that makes them sum to 1. Spreading the margin evenly makes favourites look underrated and
     * outsiders overrated, so a sign that long-priced runners have more often would look bad for that reason alone.
     *
     * @return array<string, float>|null null when chances() is
     */
    public static function fairChances(array $runners): ?array
    {
        $even = self::chances($runners);
        if ($even === null) {
            return null;
        }

        $implied = [];
        foreach ($runners as $r) {
            if (isset($even[(string) ($r['number'] ?? '')]) && ($odds = self::odds($r['odds'] ?? null)) !== null) {
                $implied[(string) $r['number']] = 1 / $odds;
            }
        }
        if (array_sum($implied) <= 1) {
            return $even; // no margin to take off (some runners without a price)
        }

        [$low, $high] = [1.0, 10.0];
        for ($i = 0; $i < 40; $i++) {
            $k   = ($low + $high) / 2;
            $sum = array_sum(array_map(static fn ($v) => $v ** $k, $implied));
            $sum > 1 ? $low = $k : $high = $k;
        }

        $fair = array_map(static fn ($v) => $v ** $high, $implied);
        $sum  = array_sum($fair);

        return array_map(static fn ($v) => $v / $sum, $fair);
    }

    /** A usable decimal price (above 1.00), or null. */
    public static function odds(mixed $odds): ?float
    {
        return is_numeric($odds) && (float) $odds > 1 ? (float) $odds : null;
    }
}
