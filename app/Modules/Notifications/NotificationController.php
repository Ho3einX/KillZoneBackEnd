<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

/** In-app notifications (polling-based; there is no WebSocket push channel). */
final class NotificationController
{
    public function __construct(private readonly NotificationService $notifications, private readonly PushService $push)
    {
    }

    private function recipient(Request $r): array
    {
        return [$r->auth->isUser() ? 'user' : 'admin', $r->auth->id];
    }

    public function index(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['unread' => 'nullable|bool', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        [$t, $id] = $this->recipient($r);
        $data = $this->notifications->list($t, $id, $page, $per, (bool) ($v['unread'] ?? false));
        $data['unread_count'] = $this->notifications->unreadCount($t, $id);
        $data['poll_after_seconds'] = 30;
        return Response::ok('notifications.list', $data);
    }

    public function unreadCount(Request $r): Response
    {
        [$t, $id] = $this->recipient($r);
        return Response::ok('common.fetched', ['unread_count' => $this->notifications->unreadCount($t, $id), 'poll_after_seconds' => 30]);
    }

    public function read(Request $r): Response
    {
        [$t, $id] = $this->recipient($r);
        $this->notifications->markRead($t, $id, (int) $r->param('id'));
        return Response::ok('notifications.marked_read', ['unread_count' => $this->notifications->unreadCount($t, $id)]);
    }

    public function readAll(Request $r): Response
    {
        [$t, $id] = $this->recipient($r);
        return Response::ok('notifications.marked_all_read', ['updated' => $this->notifications->markAllRead($t, $id), 'unread_count' => 0]);
    }

    public function testPush(Request $r): Response
    {
        return Response::ok('notifications.push_test_ok', $this->push->testConfiguration());
    }
}
