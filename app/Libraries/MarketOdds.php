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

    /** A usable decimal price (above 1.00), or null. */
    public static function odds(mixed $odds): ?float
    {
        return is_numeric($odds) && (float) $odds > 1 ? (float) $odds : null;
    }
}
