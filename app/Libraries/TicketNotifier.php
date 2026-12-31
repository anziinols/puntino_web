<?php

namespace App\Libraries;

use App\Models\PushSubscriptionModel;
use App\Models\TicketAlertModel;
use Throwable;

/**
 * Notifications about the tickets: tells every device that asked for them about a banker, a strong quinella or a strong
 * trifecta, by the bar, trifecta size and race types chosen on that device. Only on the odds of the last two minutes, when
 * the dashboard calls a race Ready. Each device is told each of the three once per race.
 *
 * Paused while Config\Puntino::$ticketAlerts is false: then race() does nothing.
 *
 * Called wherever a race's late odds are read: by an open dashboard or form guide and by the background check (php spark tickets:watch).
 */
class TicketNotifier
{
    /** Most races start a little late: a message is still worth delivering this long after the listed start. */
    private const USEFUL_AFTER = 3 * MINUTE;

    public function __construct(
        private ?WebPush $push = null,
        private ?PushSubscriptionModel $devices = null,
        private ?TicketAlertModel $alerts = null,
    ) {
        $this->push    ??= new WebPush();
        $this->devices ??= new PushSubscriptionModel();
        $this->alerts  ??= new TicketAlertModel();
    }

    /**
     * Never throws: a ticket that was saved stays saved, whatever happens to its notification.
     *
     * @param array $race    RacingFeeds::ladbrokesRace()['race'], with late odds (TicketService::isLate())
     * @param array $tickets TicketService::tickets() of $race
     *
     * @return int messages sent
     */
    public function race(string $raceId, array $race, array $tickets): int
    {
        $sent = 0;

        try {
            if (! config('Puntino')->ticketAlerts || ! $this->devices->ready()) {
                return 0;
            }
            $saved = TicketService::slim($tickets);
            $start = (int) strtotime((string) $race['start']);

            foreach ($this->devices->forType((string) $race['discipline']) as $device) {
                $found = self::found($saved, (int) $device['bar'], (int) $device['bets']);
                $new   = $this->alerts->claim($device['id'], $raceId, array_keys($found));
                if ($new === []) {
                    continue;
                }
                $result = $this->push->send($device, self::message($raceId, $race, $start, $found), $start + self::USEFUL_AFTER - time(), $raceId);
                $sent += $result === 'sent' ? 1 : 0;
                if ($result === 'failed') {
                    $this->alerts->release($device['id'], $raceId, $new);
                }
                $this->forgetIfGone($device, $result);
            }
        } catch (Throwable $e) {
            log_message('error', 'Tickets: notifications of race {race}: {msg}', ['race' => $raceId, 'msg' => $e->getMessage()]);
        }

        return $sent;
    }

    /** A message to see that notifications arrive on this device. @return string as WebPush::send() */
    public function test(array $device): string
    {
        $result = $this->push->send($device, [
            'tag'   => 'test',
            'title' => 'Notifications work',
            'body'  => 'You will be told here about bankers, strong quinellas and strong trifectas.',
            'url'   => 'dashboard',
        ], MINUTE, 'test');
        $this->forgetIfGone($device, $result);

        return $result;
    }

    /**
     * What there is to tell, by kind, in words.
     *
     * @param array $saved TicketService::slim()
     *
     * @return array<string, string> banker, quinella and trifecta
     */
    private static function found(array $saved, int $bar, int $bets): array
    {
        $pct   = static fn (float $chance): string => floor(100 * $chance + 1e-9) . '%'; // rounded down, as on the page
        $found = [];

        if ($saved['bankers'] !== []) {
            $found['banker'] = (count($saved['bankers']) > 1 ? 'Bankers ' : 'Banker ')
                . implode(', ', array_map(static fn ($b) => "{$b['number']} ({$pct($b['chance'])})", $saved['bankers']));
        }
        if (TicketStats::strong($saved, 'qgrow', $bar)) {
            ['runners' => $pairs, 'chance' => $chance] = TicketStats::ticket($saved, 'qgrow', $bar);
            $found['quinella'] = 'Strong quinella ' . $pct($chance) . ': ' . implode(', ', array_map(static fn ($pair) => implode('-', $pair), $pairs));
        }
        $trifecta = $bets === max(ExoticChances::TRIFECTA_BETS) ? 'tgrow' : "t{$bets}"; // of the biggest size: one that grows up to it
        if (TicketStats::strong($saved, $trifecta, $bar)) {
            ['runners' => $places, 'chance' => $chance] = TicketStats::ticket($saved, $trifecta, $bar);
            $boxed             = count($places[0]) === count($places[2]); // the same runners in every place
            $found['trifecta'] = 'Strong trifecta ' . $pct($chance) . ': ' . ($boxed ? 'box ' : '')
                . implode(' / ', array_map(static fn ($place) => implode('-', $place), $boxed ? [$places[0]] : $places));
        }

        return $found;
    }

    private static function message(string $raceId, array $race, int $start, array $found): array
    {
        preg_match('/^R\d+/', (string) $race['title'], $number);

        return [
            'tag'   => $raceId, // a later message about the same race replaces this one
            'title' => trim($race['meeting'] . ' ' . ($number[0] ?? '')) . ' · ' . TicketStats::DISCIPLINES[$race['discipline']],
            'start' => 1000 * $start, // shown in the device's own time zone
            'body'  => implode("\n", $found),
            'url'   => 'dashboard' . (array_keys($found) === ['banker'] ? '?view=bankers' : ''),
        ];
    }

    private function forgetIfGone(array $device, string $result): void
    {
        if ($result === 'gone') {
            $this->devices->delete($device['id']);
        }
    }
}
