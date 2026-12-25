<?php

namespace App\Libraries;

use App\Models\NotificationModel;
use App\Models\RaceAnalysisModel;
use Throwable;

/**
 * Tells a user that odds have come up for a race they saved an analysis of while it had none, so they can look at
 * the odds and decide whether to re-run it. Races that had odds which the user chose to leave out are not included.
 *
 * There is no cron: the bell (public/js/notifications.js) asks for a check every minute while a page is open.
 */
class OddsNotifier
{
    /** Most races looked up in the feed per check; the ones checked longest ago go first. */
    private const PER_CHECK = 6;

    /** No new lookup is started after this many seconds, so a slow feed cannot hold the request for long. */
    private const MAX_SECONDS = 10;

    public function __construct(
        private ?RaceAnalysisModel $analyses = null,
        private ?NotificationModel $notifications = null,
        private ?RacingFeeds $feeds = null,
    ) {
        $this->analyses      ??= new RaceAnalysisModel();
        $this->notifications ??= new NotificationModel();
        $this->feeds         ??= new RacingFeeds();
    }

    /**
     * Checks the user's waiting races, at most once a minute however many tabs are open.
     *
     * @return list<string> titles of the notifications added now
     */
    public function check(string $userId): array
    {
        $key  = 'odds_notifier_' . $userId;
        $last = cache($key);
        $last = is_array($last) ? $last : ['at' => 0, 'races' => []];
        if (time() - $last['at'] < 50) {
            return [];
        }

        $rows  = array_column(array_filter($this->analyses->waitingForOdds($userId), self::notRunYet(...)), null, 'id');
        $races = array_intersect_key($last['races'], $rows);
        uksort($rows, static fn ($a, $b) => ($races[$a] ?? 0) <=> ($races[$b] ?? 0));
        $rows = array_slice($rows, 0, self::PER_CHECK, true);
        cache()->save($key, ['at' => time(), 'races' => array_fill_keys(array_keys($rows), time()) + $races], DAY); // before the slow part: a second tab does not repeat it

        $added = [];
        $from  = microtime(true);
        foreach ($rows as $row) {
            if (microtime(true) - $from > self::MAX_SECONDS) {
                break;
            }
            try {
                $race = $this->feeds->ladbrokesRace((string) $row['race_id'])['race'] ?? [];
                $note = self::notification($row, $race);
                if ($note !== null && $this->notifications->addOnce($note)) {
                    $added[] = $note['title'];
                }
            } catch (Throwable $e) { // looked at again on a later check
                log_message('warning', 'Odds not checked for {race}: {msg}', ['race' => $row['race_id'], 'msg' => $e->getMessage()]);
            }
        }

        return $added;
    }

    /** By the start time saved with the analysis, with room for a delayed race: the feed has the current one. */
    private static function notRunYet(array $row): bool
    {
        $start = strtotime((string) (json_decode((string) $row['pre_race'], true)['start'] ?? ''));

        return $start !== false && $start > time() - HOUR;
    }

    /**
     * The notification for a saved no-odds analysis and its race as it is now, or null while the race has no usable
     * odds (same rule as the analysis: MarketOdds, 75% of the field priced) or once it is due to start.
     */
    public static function notification(array $row, array $race): ?array
    {
        $start = strtotime((string) ($race['start'] ?? ''));
        if ($start === false || $start <= time() || ! empty($race['resulted']) || MarketOdds::chances($race['runners'] ?? []) === null) {
            return null;
        }

        $name = trim((string) ($row['meeting'] ?? '') . ' ' . (string) $row['race_title']);

        return [
            'user_id'          => (string) $row['user_id'],
            'type'             => NotificationModel::ODDS_IN,
            'ref'              => $row['id'] . ' ' . $row['generated_at'], // a re-run that finds no odds again may be notified again
            'race_analysis_id' => (string) $row['id'],
            'title'            => mb_substr('Odds are in: ' . $name, 0, 255),
            'body'             => 'This race had no odds when you analysed it. View the odds and decide whether to re-run the analysis.',
            'url'              => 'form-guide?' . http_build_query(array_filter([
                'source' => $row['source'], 'date' => $row['race_date'], 'category' => $row['discipline'] ?? '', 'race' => $row['race_id'],
            ])),
            'expires_at'       => date('Y-m-d H:i:s', $start),
        ];
    }
}
