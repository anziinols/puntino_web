<?php

namespace App\Libraries;

use App\Models\DogRunModel;

/**
 * What the UK greyhounds did before: every run since July 2025, from the results of their board (RacingFeeds::dogMeetings()), kept
 * in the table dog_runs. Our own 3 of a race are worked out from it (DogScore). They are on trial since 31 December 2026 and change
 * no pick and no ticket: dev_guide/own-indicators-review.md.
 *
 * The background check (php spark tickets:watch) adds each day once it is over. The days before that have to be loaded once, with
 * php spark dogs:load 2025-07-01: until then, and when the last days are missing, there are no own 3.
 * The board allows personal, non-commercial use only and no passing on, so the runs stay in this database: they are left out of its
 * backups (DbBackupService) and must never be put in the repository.
 */
class DogHistory
{
    /** The last races of a UK day end before midnight. Three hours later its results are complete. */
    private const COMPLETE_AFTER = 3 * HOUR;

    /** A day that could not be loaded, or has no results yet, is tried again this long after. */
    private const TRY_AGAIN = HOUR;

    /** No own 3 when the last day here is longer before the race than this: a dog runs about once a week, and at Christmas nobody runs. */
    private const FRESH = 4 * DAY;

    /** What is usual on a course is the median of the times of the six months before, from this many times on. */
    private const USUAL_MONTHS = 6;
    private const USUAL_FROM   = 40;

    /** Figures further from the usual than this, in percent, are slips of the clock. */
    private const SLIP = 12;

    /** @var array<string, array{split: ?float, adjusted: ?float}> course and month => the usual times */
    private array $usual = [];

    public function __construct(
        private ?DogRunModel $runs = null,
        private ?RacingFeeds $feeds = null,
    ) {
        $this->runs  ??= new DogRunModel();
        $this->feeds ??= new RacingFeeds();
    }

    /**
     * Our own 3 of a race; null for all but flat greyhound races in the UK, and while the history is not here.
     *
     * @param array       $race    RacingFeeds::ladbrokesRace()['race']
     * @param list<array> $chances ExoticChances::forRace()['runners'] of it
     *
     * @return array|null DogScore::of()
     */
    public function ownThree(array $race, array $chances): ?array
    {
        if ($race['discipline'] !== 'G' || ($race['country'] ?? '') !== 'UK' || preg_match('/\bhcp\b|handicap|hurdle/i', $race['title'])) {
            return null;
        }
        $day  = gmdate('Y-m-d', strtotime($race['start']));
        $last = $this->runs->lastDay();
        if ($last === null || strtotime($day) - strtotime($last) > self::FRESH) {
            return null;
        }

        $dogs = array_map(self::letters(...), array_column($chances, 'name', 'number'));
        $runs = $this->runs->before(array_values($dogs), $day);

        return DogScore::of($race, $chances, array_map(static fn ($dog) => $runs[$dog] ?? [], $dogs),
            $this->runs->traps(self::track($race['meeting']), (int) $race['distance'], $day), $day);
    }

    /**
     * For the background check: adds the first day that is over and not here yet. Nothing without an earlier day to go on from.
     *
     * @return array{day: string, races: int}|null null = there was nothing to add
     */
    public function catchUp(): ?array
    {
        $day   = $this->runs->lastDay();
        $until = gmdate('Y-m-d', time() - self::COMPLETE_AFTER - DAY);
        if ($day === null || $day >= $until || cache('dog_history_tried')) {
            return null;
        }
        cache()->save('dog_history_tried', true, self::TRY_AGAIN);

        while ($day < $until) {
            $day   = gmdate('Y-m-d', strtotime($day) + DAY);
            $races = $this->load($day);
            if ($races > 0) { // none = nobody ran, or no results yet: only a later day can tell
                cache()->delete('dog_history_tried');

                return ['day' => $day, 'races' => $races];
            }
        }

        return null;
    }

    /** Adds the races of a day. A race that is already here stays as it is. */
    public function load(string $date): int
    {
        return $this->add($this->feeds->dogMeetings($date));
    }

    /**
     * Adds the races of some meetings, all on one day: a day is here as a whole or not at all. What is usual on a course comes
     * from the months before, so days have to be added in their order.
     *
     * @param list<array> $meetings RacingFeeds::dogMeetings()
     *
     * @return int how many races
     */
    public function add(array $meetings): int
    {
        $rows  = [];
        $races = 0;
        foreach ($meetings as $meeting) {
            foreach ($meeting['races'] ?? [] as $race) {
                $runs = $this->runsOf((string) $meeting['trackName'], $race);
                array_push($rows, ...$runs);
                $races += $runs === [] ? 0 : 1;
            }
        }
        $this->runs->add($rows);

        return $races;
    }

    /** The runs of a flat race that is no handicap, as rows of dog_runs. Dogs that were withdrawn did not run, nor did any in a race that was void. */
    private function runsOf(string $meeting, array $race): array
    {
        $dogs = array_filter($race['traps'] ?? [], static fn ($t) => ! empty($t['resultPosition']) && stripos((string) ($t['resultComment'] ?? ''), 'norace') === false);
        if (($race['raceType'] ?? '') !== 'Flat' || ! empty($race['raceHandicap']) || empty($race['raceDistance']) || $dogs === []) {
            return [];
        }
        [$d, $m, $y] = explode('/', $race['raceDate']);
        $course      = ['track' => self::track($meeting), 'distance' => (int) $race['raceDistance']];
        $usual       = $this->usual(...$course, month: "{$y}-{$m}");
        $time        = static fn (array $t, string $what): ?float => (float) ($t["result{$what}Time"] ?? 0) ?: null;

        $runs = [];
        foreach ($dogs as $t) {
            $split    = $time($t, 'Sectional');
            $run      = $time($t, 'Run');
            $adjusted = $time($t, 'Adjusted');
            $runs[]   = ['race_id' => (int) $race['raceId'], 'race_date' => "{$y}-{$m}-{$d}"] + $course + [
                'trap'     => (int) $t['trapNumber'],
                'dog'      => mb_substr(self::letters($t['dogName']), 0, 40),
                'position' => (int) $t['resultPosition'],
                'odds'     => empty($t['resultPriceDenominator']) ? null : round($t['resultPriceNumerator'] / $t['resultPriceDenominator'] + 1, 2),
                'said'     => null,
                'split'    => $split,
                'run'      => $run,
                'adjusted' => $adjusted,
            ] + self::figures($split, $run, $adjusted, $usual);
        }

        return self::withChances($runs);
    }

    /**
     * How a dog ran against what is usual on the course, in percent: speed = its time for the race, style = the part after the
     * split less the part before it. Null = not all of its times are known, or one of them cannot be right.
     *
     * @return array{speed: ?float, style: ?float}
     */
    private static function figures(?float $split, ?float $run, ?float $adjusted, array $usual): array
    {
        ['split' => $usualSplit, 'adjusted' => $usualRun] = $usual;
        $sane = static fn (?float $percent, int $limit = self::SLIP): ?float => $percent !== null && abs($percent) < $limit ? round($percent, 2) : null;

        $start  = $split !== null && $usualSplit !== null ? $sane(100 * ($usualSplit - $split) / $usualSplit, 15) : null;
        $finish = $start !== null && $run !== null && $usualRun !== null ? $sane(100 * ($usualRun - $usualSplit - $run + $split) / $usualRun) : null;

        return [
            'speed' => $sane($adjusted !== null && $usualRun !== null ? 100 * ($usualRun - $adjusted) / $usualRun : null),
            'style' => $finish === null ? null : $finish - $start,
        ];
    }

    /** The usual times of a course in a month: the medians of the months before it. */
    private function usual(string $track, int $distance, string $month): array
    {
        return $this->usual["{$track} {$distance} {$month}"] ??= array_map(function (string $time) use ($track, $distance, $month): ?float {
            $times = $this->runs->times($time, $track, $distance, date('Y-m-01', strtotime("{$month}-01 -" . self::USUAL_MONTHS . ' months')), "{$month}-01");
            $n     = count($times);

            return $n < self::USUAL_FROM ? null : ($times[intdiv($n - 1, 2)] + $times[intdiv($n, 2)]) / 2;
        }, ['split' => 'split', 'adjusted' => 'adjusted']);
    }

    /** Runs with the chance each dog had of a first-three finish by the starting prices, where these are all known and the race has a clear result. */
    private static function withChances(array $runs): array
    {
        $odds   = array_filter(array_column($runs, 'odds', 'trap'), static fn ($o) => $o > 1);
        $placed = array_filter(array_column($runs, 'position'), static fn ($p) => $p <= 3);
        sort($placed);
        if (count($odds) < max(count($runs), ExoticChances::MIN_RUNNERS) || $placed !== [1, 2, 3]) {
            return $runs;
        }
        $race = ['discipline' => 'G', 'runners' => array_map(static fn ($trap, $o) => ['number' => $trap, 'odds' => $o], array_keys($odds), $odds)];
        $said = array_column(ExoticChances::chances($race)['runners'], 'first3', 'number');

        return array_map(static fn ($run) => ['said' => round($said[$run['trap']], 4)] + $run, $runs);
    }

    /** "The Valley Am", "Central Park Bags": the feed adds the kind of meeting to the board's name of the track. */
    private static function track(string $meeting): string
    {
        return self::letters(preg_replace('/^the\s|\s(?:bags|am|pm|eve)$/i', '', trim($meeting)));
    }

    private static function letters(string $name): string
    {
        return preg_replace('/[^a-z]/', '', strtolower($name));
    }
}
