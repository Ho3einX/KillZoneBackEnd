<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Lang;
use App\Services\SettingsService;
use App\Support\Paginator;

/**
 * Persists in-app notifications (Persian text from the catalog) and, when push
 * is enabled, enqueues a push delivery in the outbox. Push failures never
 * affect the in-app notification. Push is delivered by cron (no daemon).
 */
final class NotificationService
{
    public const DEEP_LINK_TYPES = ['room', 'team', 'wallet', 'ticket', 'deposit', 'withdrawal', 'profile', 'announcement', 'invitation'];

    public function __construct(private readonly Database $db, private readonly SettingsService $settings)
    {
    }

    public function notifyUser(int $userId, string $type, array $params = [], ?string $linkType = null, int|string|null $linkId = null, array $data = []): int
    {
        return $this->create('user', $userId, $type, $params, $linkType, $linkId, $data);
    }

    public function notifyAdmin(int $adminId, string $type, array $params = [], ?string $linkType = null, int|string|null $linkId = null): int
    {
        return $this->create('admin', $adminId, $type, $params, $linkType, $linkId, []);
    }

    /** Notify the owner and every active admin holding $permission. */
    public function notifyStaff(string $permission, string $type, array $params = []): void
    {
        $ids = $this->db->column(
            "SELECT DISTINCT a.id FROM admins a LEFT JOIN role_permissions rp ON rp.role_id = a.role_id
             WHERE a.status = 'active' AND (a.is_owner = 1 OR rp.permission_code = ?)",
            [$permission]
        );
        foreach ($ids as $id) {
            $this->notifyAdmin((int) $id, $type, $params);
        }
    }

    public function create(string $recipientType, int $recipientId, string $type, array $params, ?string $linkType, int|string|null $linkId, array $data): int
    {
        if ($linkType !== null && !in_array($linkType, self::DEEP_LINK_TYPES, true)) {
            $linkType = null;
            $linkId = null;
        }
        $id = $this->db->insert('notifications', [
            'recipient_type' => $recipientType,
            'recipient_id' => $recipientId,
            'type' => $type,
            'title' => mb_substr(Lang::get("notifications.templates.$type.title", $params), 0, 255),
            'body' => Lang::get("notifications.templates.$type.body", $params),
            'deep_link_type' => $linkType,
            'deep_link_id' => $linkId === null ? null : (string) $linkId,
            'data_json' => $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => Clock::db(),
        ]);
        if ($recipientType === 'user' && $this->settings->moduleEnabled('push')) {
            $this->db->insert('push_outbox', [
                'notification_id' => $id,
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => Clock::db(),
                'created_at' => Clock::db(),
            ]);
        }
        return $id;
    }

    public function list(string $type, int $id, int $page, int $perPage, bool $unreadOnly): array
    {
        $w = 'recipient_type = ? AND recipient_id = ?' . ($unreadOnly ? ' AND read_at IS NULL' : '');
        return Paginator::paginate($this->db, "SELECT * FROM notifications WHERE $w", "SELECT COUNT(*) FROM notifications WHERE $w", [$type, $id], 'id DESC', $page, $perPage, [self::class, 'present']);
    }

    public static function present(array $n): array
    {
        return [
            'id' => (int) $n['id'],
            'type' => $n['type'],
            'title' => $n['title'],
            'body' => $n['body'],
            'deep_link' => $n['deep_link_type'] ? ['type' => $n['deep_link_type'], 'id' => $n['deep_link_id']] : null,
            'data' => $n['data_json'] ? json_decode($n['data_json'], true) : null,
            'read' => $n['read_at'] !== null,
            'read_at' => Clock::iso($n['read_at']),
            'created_at' => Clock::iso($n['created_at']),
        ];
    }

    public function unreadCount(string $type, int $id): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM notifications WHERE recipient_type = ? AND recipient_id = ? AND read_at IS NULL', [$type, $id]);
    }

    public function markRead(string $type, int $recipientId, int $notificationId): bool
    {
        $exists = $this->db->value('SELECT 1 FROM notifications WHERE id = ? AND recipient_type = ? AND recipient_id = ?', [$notificationId, $type, $recipientId]);
        if (!$exists) {
            throw \App\Core\ApiException::notFound();
        }
        $this->db->run('UPDATE notifications SET read_at = ? WHERE id = ? AND read_at IS NULL', [Clock::db(), $notificationId]);
        return true;
    }

    public function markAllRead(string $type, int $recipientId): int
    {
        return $this->db->run('UPDATE notifications SET read_at = ? WHERE recipient_type = ? AND recipient_id = ? AND read_at IS NULL', [Clock::db(), $type, $recipientId])->rowCount();
    }
}
