<?php

namespace App\Controllers;

use App\Libraries\ExoticChances;
use App\Libraries\TicketNotifier;
use App\Libraries\TicketStats;
use App\Libraries\WebPush;
use App\Models\PushSubscriptionModel;

/**
 * The notifications of the Tickets page on the user's own devices (public/js/ticket_alerts.js). JSON. While they are paused
 * (Config\Puntino::$ticketAlerts) they can only be turned off.
 * POST tickets/alerts         turn them on for this device, or update its choices: endpoint, p256dh and auth from the
 *                             browser, bar, bets and types from the page
 * POST tickets/alerts/test    send this device a test message (endpoint)
 * POST tickets/alerts/delete  turn them off for this device (endpoint)
 */
class TicketAlerts extends BaseController
{
    public function save()
    {
        if (! config('Puntino')->ticketAlerts) {
            return $this->paused();
        }
        if ($this->throttled('ticket-alerts', 30)) {
            return $this->tooOften();
        }
        ['endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth] = $keys = $this->posted(['endpoint', 'p256dh', 'auth']);
        ['bar' => $bar, 'bets' => $bets, 'types' => $types]            = $this->posted(['bar', 'bets', 'types']);

        if (! WebPush::isValid($endpoint, $p256dh, $auth)) {
            return $this->reply(422, ['error' => 'This browser gave an address for notifications that is not supported.']);
        }
        if (! in_array((int) $bar, ExoticChances::BARS, true) || ! in_array((int) $bets, ExoticChances::TRIFECTA_BETS, true)) {
            return $this->reply(422, ['error' => 'Unknown choice. Reload the page and try again.']);
        }

        (new PushSubscriptionModel())->keep($keys + [
            'user_id' => session()->get('user_id'),
            'bar'     => (int) $bar,
            'bets'    => (int) $bets,
            'types'   => implode('', array_intersect(array_keys(TicketStats::DISCIPLINES), str_split($types))),
        ]);

        return $this->reply(200, ['on' => true]);
    }

    public function test()
    {
        if (! config('Puntino')->ticketAlerts) {
            return $this->paused();
        }
        if ($this->throttled('ticket-alerts-test', 6)) {
            return $this->tooOften();
        }
        $device = $this->device();
        if ($device === null) {
            return $this->reply(404, ['error' => 'Notifications are not on for this device. Turn them off and on again.']);
        }
        session()->close(); // the push service can be slow: do not hold the session lock

        return match ((new TicketNotifier())->test($device)) {
            'sent'  => $this->reply(200, ['sent' => true]),
            'gone'  => $this->reply(410, ['error' => 'This device no longer accepts notifications. Turn them off and on again.']),
            default => $this->reply(502, ['error' => 'The notification could not be sent. Try again in a moment.']),
        };
    }

    public function delete()
    {
        $device = $this->device();
        if ($device !== null) {
            (new PushSubscriptionModel())->delete($device['id']);
        }

        return $this->reply(200, ['on' => false]);
    }

    /** This device, when it is the signed-in user's. */
    private function device(): ?array
    {
        return (new PushSubscriptionModel())->ofUser((string) session()->get('user_id'), $this->posted(['endpoint'])['endpoint']);
    }

    /** @return array<string, string> */
    private function posted(array $keys): array
    {
        return array_combine($keys, array_map(fn ($key) => is_string($v = $this->request->getPost($key)) ? trim($v) : '', $keys));
    }

    private function paused()
    {
        return $this->reply(409, ['error' => 'Notifications are paused for now.']);
    }

    private function tooOften()
    {
        return $this->reply(429, ['error' => 'Too many requests. Wait a moment and try again.']);
    }

    private function reply(int $status, array $body)
    {
        return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store')->setJSON($body);
    }
}
