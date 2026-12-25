<?php

namespace App\Controllers;

use App\Libraries\OddsNotifier;
use App\Models\NotificationModel;
use Throwable;

/** JSON endpoints of the bell in the top bar (public/js/notifications.js). Signed-in users, own notifications only. */
class Notifications extends BaseController
{
    /** GET notifications: the newest notifications and how many are unread. */
    public function index()
    {
        $userId = (string) session()->get('user_id');
        session()->close();

        return $this->list($userId);
    }

    /** POST notifications/check: looks for new events first. "added" = titles of the notifications this call made. */
    public function check()
    {
        $userId = (string) session()->get('user_id');
        session()->close(); // the feed may be slow: keep the rest of the page responsive

        $added = [];
        try {
            $added = (new OddsNotifier())->check($userId);
        } catch (Throwable $e) {
            log_message('error', 'Odds check failed: {msg}', ['msg' => $e->getMessage()]);
        }

        return $this->list($userId, $added);
    }

    /** POST notifications/read  (JSON: id): marks that one read, or all of them without an id. */
    public function read()
    {
        $userId = (string) session()->get('user_id');
        $id     = ($this->request->getJSON(true) ?? [])['id'] ?? null;
        (new NotificationModel())->markRead($userId, is_string($id) ? $id : null);

        return $this->list($userId);
    }

    private function list(string $userId, array $added = [])
    {
        $now   = date('Y-m-d H:i:s');
        $items = array_map(static fn ($n) => [
            'id'      => $n['id'],
            'title'   => $n['title'],
            'body'    => (string) $n['body'],
            'url'     => $n['url'] === null ? null : site_url($n['url']),
            'at'      => date('c', strtotime($n['created_at'])),
            'expired' => $n['expires_at'] !== null && $n['expires_at'] <= $now,
            'unread'  => $n['read_at'] === null && ($n['expires_at'] === null || $n['expires_at'] > $now),
        ], (new NotificationModel())->recentFor($userId));

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON([
            'items'  => $items,
            'unread' => count(array_filter($items, static fn ($n) => $n['unread'])),
            'added'  => $added,
        ]);
    }
}
