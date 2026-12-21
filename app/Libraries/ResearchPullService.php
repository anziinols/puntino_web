<?php

namespace App\Libraries;

use App\Models\BenterModelModel;
use App\Models\ResearchRaceModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Pulls resulted races from the racing feed into research_races and trains the Benter model on them. Runs in the background
 * (spark research:pull, started by start()) and writes its progress to writable/research/pull.json, which the page
 * polls. One pull at a time; races already stored are skipped, so a pull can be repeated or resumed.
 *
 * The feed only serves races up to 2 weeks old (it answers "requested meetings/events cannot be over 2 weeks old"),
 * so a date range is limited to the last MAX_DAYS_BACK days. Prices are the feed's final prices (and opening
 * prices from its price history), not the prices at any set time before the start.
 */
class ResearchPullService
{
    public const MAX_DAYS_BACK = 13;

    /** Races an update pulls unless the user chooses another number, and the most it accepts. */
    public const DEFAULT_LIMIT = 1000;
    public const MAX_LIMIT     = 5000;

    /** Pause between race requests, to go easy on the feed. */
    private const PAUSE_MS = 150;

    /** Newest races of a type the model is trained on: enough to be reliable, few enough to take seconds. */
    private const MAX_TRAINING_RACES = 6000;

    /** A pull stops after this many failed races in a row (the feed or the database is down). */
    private const MAX_ERRORS_IN_A_ROW = 15;

    /** A running pull that has not written progress for this long is treated as dead. */
    private const STALE_SECONDS = 600;

    /** Race statuses in the meeting list that have a result. */
    private const DONE = ['Final', 'Interim', 'Paying', 'Closed'];

    public function __construct(private ?RacingFeeds $feeds = null, private ?ResearchRaceModel $model = null)
    {
        $this->feeds ??= new RacingFeeds();
        $this->model ??= new ResearchRaceModel();
    }

    /** Earliest and latest date a pull may ask for (YYYY-MM-DD, UTC). */
    public static function window(?int $now = null): array
    {
        $now ??= time();

        return ['min' => gmdate('Y-m-d', $now - self::MAX_DAYS_BACK * 86400), 'max' => gmdate('Y-m-d', $now)];
    }

    /**
     * Checks a request and returns [from, to, types]. Throws InvalidArgumentException with a message for the user.
     *
     * @return array{0: string, 1: string, 2: list<string>}
     */
    public static function validate(string $from, string $to, array $types, ?int $now = null): array
    {
        $w     = self::window($now);
        $isDay = static fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
        if (! $isDay($from) || ! $isDay($to)) {
            throw new InvalidArgumentException('Choose a start and an end date.');
        }
        if ($from > $to) {
            throw new InvalidArgumentException('The start date must be on or before the end date.');
        }
        if ($from < $w['min'] || $to > $w['max']) {
            throw new InvalidArgumentException("The racing feed only keeps the last 2 weeks: choose dates from {$w['min']} to {$w['max']}.");
        }
        $types = array_values(array_intersect(RacingFeeds::CATEGORIES, $types));
        if ($types === []) {
            throw new InvalidArgumentException('Choose at least one race type.');
        }

        return [$from, $to, $types];
    }

    /** The current or last pull's progress, or null if none has run. 'running' is false once it has stalled. */
    public static function progress(): ?array
    {
        $file = self::file();
        $p    = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($p)) {
            return null;
        }
        if (($p['status'] ?? '') === 'running' && time() - (int) ($p['updated'] ?? 0) > self::STALE_SECONDS) {
            $p['status']  = 'failed';
            $p['message'] = 'The pull stopped responding. Start it again: races already pulled are kept.';
        }

        return $p;
    }

    /**
     * Starts an update of one race type's model in the background: pulls up to $limit races of the last 2 weeks that are
     * not stored yet, newest first, then trains (0 = train only). Throws InvalidArgumentException when a pull is
     * running already or the limit is out of range.
     */
    public static function start(string $type, int $limit, string $userId): void
    {
        if ($limit < 0 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('Choose between 0 and ' . number_format(self::MAX_LIMIT) . ' races.');
        }
        ['min' => $from, 'max' => $to] = self::window();
        if ((self::progress()['status'] ?? '') === 'running') {
            throw new InvalidArgumentException('A pull is running already. Wait for it to finish.');
        }
        self::write(['status' => 'running', 'phase' => 'listing', 'from' => $from, 'to' => $to, 'types' => [$type], 'by' => $userId,
            'total' => 0, 'done' => 0, 'saved' => 0, 'skipped' => 0, 'failed' => 0, 'started' => time(), 'message' => 'Starting…']);
        BackgroundSpark::start('research:pull', ['--from', $from, '--to', $to, '--types', $type, '--limit', (string) $limit, '--train']);
    }

    /**
     * The pull itself (spark research:pull): lists the resulted races, skips those stored, fetches and saves the rest.
     *
     * @param list<string> $types
     * @param bool         $train train each race type's model afterwards
     * @param int|null     $limit most races to pull of each type, newest first (null = every one in the range)
     * @param callable|null $log  receives one line per notable event (CLI output)
     *
     * @return array the final progress
     */
    public function run(string $from, string $to, array $types, bool $train = false, ?int $limit = null, ?callable $log = null): array
    {
        $log ??= static fn (string $line) => null;
        $p     = (self::progress() ?? []) + ['by' => ''];
        $p     = ['status' => 'running', 'phase' => 'listing', 'from' => $from, 'to' => $to, 'types' => $types, 'by' => $p['by'],
            'total' => 0, 'done' => 0, 'saved' => 0, 'skipped' => 0, 'failed' => 0, 'started' => time(), 'message' => 'Listing meetings…'];
        self::write($p);

        try {
            // 1. The resulted races not stored yet, newest first, up to $limit of each type: race id => [meeting date, country]
            $todo   = [];
            $stored = 0;
            foreach ($limit === 0 ? [] : $types as $type) {
                $new = [];
                for ($day = strtotime($to); $day >= strtotime($from) && ($limit === null || count($new) < $limit); $day -= 86400) {
                    [$missing, $have] = $this->missing(gmdate('Y-m-d', $day), $type);
                    $new    += $missing;
                    $stored += $have;
                }
                $todo += array_slice($new, 0, $limit, true);
            }

            $p = array_merge($p, ['phase' => 'pulling', 'total' => count($todo), 'skipped' => $stored,
                'message' => count($todo) . ' races to pull.']);
            self::write($p);
            $log($p['message']);

            // 2. Fetch and save each race; stop when errors keep coming (feed or database down)
            $errors = 0;
            foreach ($todo as $id => [$date, $country]) {
                try {
                    $race = $this->fetch((string) $id);
                    $row  = ! empty($race['resulted']) ? ResearchRaceModel::rowFor((string) $id, $race, $date, $country) : null;
                    if ($row !== null) {
                        $this->model->store($row);
                        $p['saved']++;
                    } else {
                        $p['failed']++;
                    }
                    $errors = 0;
                } catch (Throwable $e) {
                    $p['failed']++;
                    $log("  {$date} {$id}: " . $e->getMessage());
                    if (++$errors >= self::MAX_ERRORS_IN_A_ROW) {
                        throw new RuntimeException("{$errors} errors in a row, last: " . $e->getMessage() . '. Races pulled so far are kept.');
                    }
                }
                $p['done']++;
                if ($p['done'] % 10 === 0) {
                    $p['message'] = "Pulled {$p['done']} of {$p['total']} races.";
                    self::write($p);
                }
                usleep(self::PAUSE_MS * 1000);
            }

            $trained = '';
            if ($train) {
                self::write($p = array_merge($p, ['phase' => 'training', 'message' => 'Training the model…']));
                foreach ($types as $type) {
                    $trained .= ' ' . $this->train($type, (string) $p['by']);
                }
            }

            $p = array_merge($p, ['status' => 'done', 'phase' => 'done', 'finished' => time(),
                'message' => "Done: {$p['saved']} races saved" . ($p['failed'] ? ", {$p['failed']} without a result or not reachable" : '')
                    . ($p['skipped'] ? ", {$p['skipped']} stored already" : '') . '.' . $trained]);
        } catch (Throwable $e) {
            $p = array_merge($p, ['status' => 'failed', 'finished' => time(), 'message' => 'The pull failed: ' . $e->getMessage()]);
        }

        self::write($p);
        $log($p['message']);

        return $p;
    }

    /**
     * One day's resulted races of a type that are not stored yet, latest start first, and how many are stored.
     *
     * @return array{0: array<string, array{0: string, 1: string}>, 1: int}
     */
    private function missing(string $date, string $type): array
    {
        $races = $starts = [];
        foreach ($this->feeds->ladbrokesMeetings($date, $type)['meetings'] as $m) {
            foreach ($m['races'] as $r) {
                if ($r['id'] !== '' && in_array($r['status'], self::DONE, true)) {
                    $races[$r['id']]  = [$m['date'] ?: $date, (string) $m['country']];
                    $starts[$r['id']] = (int) strtotime((string) $r['start']);
                }
            }
        }
        arsort($starts);
        $stored = $this->model->storedIds(array_keys($races));

        return [array_diff_key(array_replace($starts, $races), array_flip($stored)), count($stored)];
    }

    /** Trains and saves one race type's model; returns a sentence on how it went. */
    private function train(string $type, string $userId): string
    {
        $name = AnalysisStats::DISCIPLINES[$type];
        try {
            $model = BenterModel::train($this->model->trainingRows($type, self::MAX_TRAINING_RACES), $type);
        } catch (RuntimeException $e) {
            return "{$name} model not trained: " . $e->getMessage();
        }
        (new BenterModelModel())->insert([
            'discipline' => $type,
            'races'      => $model['races']['all'],
            'proven'     => $model['holdout']['proven'] ? 1 : 0,
            'model'      => json_encode($model),
            'created_by' => $userId !== '' ? $userId : null,
        ]);

        return "{$name} model trained on " . number_format($model['races']['all']) . ' races.';
    }

    /** One race from the feed; waits and tries again when the feed says there were too many requests. */
    private function fetch(string $id): array
    {
        for ($try = 1; ; $try++) {
            try {
                return $this->feeds->ladbrokesRace($id, true, true)['race'] ?? [];
            } catch (RuntimeException $e) {
                if ($try >= 5 || ! str_contains($e->getMessage(), 'HTTP 429')) {
                    throw $e;
                }
                sleep(20 * $try);
            }
        }
    }

    private static function file(): string
    {
        return WRITEPATH . 'research' . DIRECTORY_SEPARATOR . 'pull.json';
    }

    private static function write(array $p): void
    {
        $p['updated'] = time();
        if (! is_dir(dirname(self::file()))) {
            mkdir(dirname(self::file()), 0775, true);
        }
        file_put_contents(self::file(), json_encode($p), LOCK_EX);
    }
}
