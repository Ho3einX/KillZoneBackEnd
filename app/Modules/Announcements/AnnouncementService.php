<?php

declare(strict_types=1);

namespace App\Modules\Announcements;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Lang;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Paginator;
use App\Support\Uuid;

/** Owner/staff announcements with target audience and optional in-app (and push) fan-out. */
final class AnnouncementService
{
    public function __construct(private readonly Database $db, private readonly AuditService $audit, private readonly SettingsService $settings)
    {
    }

    public static function present(array $a, bool $staff = false): array
    {
        $o = [
            'id' => $a['public_id'],
            'title' => $a['title'],
            'body' => $a['body'],
            'image_file_id' => $a['image_file_id'],
            'starts_at' => Clock::iso($a['starts_at']),
            'ends_at' => Clock::iso($a['ends_at']),
            'created_at' => Clock::iso($a['created_at']),
        ];
        if ($staff) {
            $o += ['audience' => $a['audience'], 'audience_value' => $a['audience_value'], 'active' => (bool) $a['active'], 'notify' => (bool) $a['notify'], 'notified_at' => Clock::iso($a['notified_at']), 'archived_at' => Clock::iso($a['archived_at'])];
        }
        return $o;
    }

    /** Active announcements visible to a user. */
    public function forUser(array $user, int $limit = 20): array
    {
        $now = Clock::db();
        $tier = $this->db->value('SELECT id FROM rank_tiers WHERE min_score <= ? AND (max_score IS NULL OR max_score > ?) LIMIT 1', [(int) $user['score'], (int) $user['score']]);
        $rows = $this->db->all(
            "SELECT * FROM announcements WHERE active = 1 AND archived_at IS NULL AND (starts_at IS NULL OR starts_at <= ?) AND (ends_at IS NULL OR ends_at > ?)
             AND (audience = 'all_users' OR (audience = 'rank_tier' AND audience_value = ?)) ORDER BY id DESC LIMIT " . max(1, min(50, $limit)),
            [$now, $now, (string) $tier]
        );
        return array_map([self::class, 'present'], $rows);
    }

    public function list(int $page, int $perPage): array
    {
        return Paginator::paginate($this->db, 'SELECT * FROM announcements WHERE archived_at IS NULL', 'SELECT COUNT(*) FROM announcements WHERE archived_at IS NULL', [], 'id DESC', $page, $perPage, fn ($a) => self::present($a, true));
    }

    public function create(AuthContext $a, array $v): array
    {
        if (($v['audience'] ?? 'all_users') === 'rank_tier' && !$this->db->value('SELECT 1 FROM rank_tiers WHERE id = ?', [(int) ($v['audience_value'] ?? 0)])) {
            throw \App\Core\ValidationException::field('audience', 'validation.in');
        }
        $now = Clock::db();
        $id = $this->db->insert('announcements', [
            'public_id' => Uuid::v4(), 'title' => $v['title'], 'body' => $v['body'], 'audience' => $v['audience'] ?? 'all_users',
            'audience_value' => isset($v['audience_value']) ? (string) $v['audience_value'] : null, 'image_file_id' => $v['image_file_id'] ?? null,
            'starts_at' => $v['starts_at'] ?? null, 'ends_at' => $v['ends_at'] ?? null, 'active' => 1, 'notify' => !empty($v['notify']) ? 1 : 0,
            'created_by' => $a->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $row = $this->db->one('SELECT * FROM announcements WHERE id = ?', [$id]);
        if ((int) $row['notify'] === 1) {
            $this->fanOut($row);
        }
        $this->audit->log('announcements.created', 'announcement', $id, null, $v);
        return self::present($this->db->one('SELECT * FROM announcements WHERE id = ?', [$id]), true);
    }

    /** Set-based fan-out (single INSERT ... SELECT) to stay within shared-hosting limits. */
    private function fanOut(array $a): void
    {
        $title = mb_substr(Lang::get('notifications.templates.announcement.title', ['title' => $a['title']]), 0, 255);
        $body = Lang::get('notifications.templates.announcement.body', ['body' => $a['body']]);
        $now = Clock::db();
        $where = "status NOT IN ('banned')";
        $p = [];
        if ($a['audience'] === 'rank_tier') {
            $t = $this->db->one('SELECT * FROM rank_tiers WHERE id = ?', [(int) $a['audience_value']]);
            $where .= ' AND score >= ?' . ($t['max_score'] !== null ? ' AND score < ?' : '');
            $p[] = (int) $t['min_score'];
            if ($t['max_score'] !== null) {
                $p[] = (int) $t['max_score'];
            }
        }
        if ($a['audience'] === 'staff') {
            $this->db->run(
                "INSERT INTO notifications (recipient_type, recipient_id, type, title, body, deep_link_type, deep_link_id, created_at)
                 SELECT 'admin', id, 'announcement', ?, ?, 'announcement', ?, ? FROM admins WHERE status = 'active'",
                [$title, $body, $a['public_id'], $now]
            );
        } else {
            $this->db->run(
                "INSERT INTO notifications (recipient_type, recipient_id, type, title, body, deep_link_type, deep_link_id, created_at)
                 SELECT 'user', id, 'announcement', ?, ?, 'announcement', ?, ? FROM users WHERE $where",
                array_merge([$title, $body, $a['public_id'], $now], $p)
            );
            if ($this->settings->moduleEnabled('push')) {
                $this->db->run(
                    "INSERT IGNORE INTO push_outbox (notification_id, status, attempts, next_attempt_at, created_at)
                     SELECT id, 'pending', 0, ?, ? FROM notifications WHERE type = 'announcement' AND deep_link_id = ? AND recipient_type = 'user'",
                    [$now, $now, $a['public_id']]
                );
            }
        }
        $this->db->update('announcements', ['notified_at' => $now], 'id = ?', [$a['id']]);
    }

    public function update(string $publicId, array $v): array
    {
        $a = $this->db->one('SELECT * FROM announcements WHERE public_id = ?', [$publicId]) ?? throw ApiException::notFound();
        if (isset($v['active'])) {
            $v['active'] = $v['active'] ? 1 : 0;
        }
        $v['updated_at'] = Clock::db();
        $this->db->update('announcements', $v, 'id = ?', [$a['id']]);
        $this->audit->log('announcements.updated', 'announcement', $a['id'], array_intersect_key($a, $v), $v);
        return self::present($this->db->one('SELECT * FROM announcements WHERE id = ?', [$a['id']]), true);
    }

    public function archive(string $publicId): void
    {
        $a = $this->db->one('SELECT * FROM announcements WHERE public_id = ?', [$publicId]) ?? throw ApiException::notFound();
        $this->db->update('announcements', ['archived_at' => Clock::db(), 'active' => 0], 'id = ?', [$a['id']]);
        $this->audit->log('announcements.archived', 'announcement', $a['id']);
    }
}
