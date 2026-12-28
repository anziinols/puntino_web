<?php

namespace App\Libraries;

/** A race from the feed (RacingFeeds::ladbrokesRace()) as the AI chat reads it. Pure: no database or feed access. */
final class RaceCard
{
    /** Everything on the form guide page except the result, silks and ids, with each runner's market chance (market_pct). */
    public static function context(array $race): array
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
            'status'     => $race['status'] ?? '',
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
}
