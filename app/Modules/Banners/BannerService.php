<?php

declare(strict_types=1);

namespace App\Modules\Banners;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Core\ValidationException;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Paginator;
use App\Support\UrlRules;
use App\Support\Uuid;

/**
 * Banners. Click actions are validated server-side: external URLs must be
 * https (optionally host-allowlisted) - no javascript:/data:/relative redirects;
 * internal screens come from a fixed allowlist; room/tournament targets must exist.
 */
final class BannerService
{
    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
        private readonly \App\Modules\Uploads\FileService $files,
    ) {
    }

    public function validateAction(string $type, ?string $value): ?string
    {
        switch ($type) {
            case 'none':
                return null;
            case 'external_url':
                if (!$value || !UrlRules::isSafeUrl($value, ['https']) || !UrlRules::hostAllowed($value, (array) $this->settings->get('banners.allowed_external_hosts', []))) {
                    throw new ValidationException(['action_value' => [__('banners.action_invalid')]]);
                }
                return $value;
            case 'internal_screen':
                if (!in_array($value, (array) $this->settings->get('banners.internal_screens', []), true)) {
                    throw new ValidationException(['action_value' => [__('banners.action_invalid')]]);
                }
                return $value;
            case 'room':
            case 'tournament':
                $room = $value ? $this->db->one("SELECT kind FROM rooms WHERE public_id = ? AND status <> 'draft'", [$value]) : null;
                if (!$room || ($type === 'tournament' && $room['kind'] !== 'tournament')) {
                    throw new ValidationException(['action_value' => [__('banners.action_invalid')]]);
                }
                return $value;
        }
        throw new ValidationException(['action_type' => [__('banners.action_invalid')]]);
    }

    public static function present(array $b, bool $staff = false): array
    {
        $o = [
            'id' => $b['public_id'],
            'title' => $b['title'],
            'description' => $b['description'],
            'image_file_id' => $b['image_file_id'],
            'action' => ['type' => $b['action_type'], 'value' => $b['action_value']],
            'sort_order' => (int) $b['sort_order'],
            'starts_at' => Clock::iso($b['starts_at']),
            'ends_at' => Clock::iso($b['ends_at']),
        ];
        if ($staff) {
            $o['active'] = (bool) $b['active'];
            $o['archived_at'] = Clock::iso($b['archived_at']);
        }
        return $o;
    }

    public function active(int $limit = 20): array
    {
        $now = Clock::db();
        return array_map([self::class, 'present'], $this->db->all(
            'SELECT * FROM banners WHERE active = 1 AND archived_at IS NULL AND (starts_at IS NULL OR starts_at <= ?) AND (ends_at IS NULL OR ends_at > ?) ORDER BY sort_order, id DESC LIMIT ' . max(1, min(50, $limit)),
            [$now, $now]
        ));
    }

    public function list(int $page, int $perPage): array
    {
        return Paginator::paginate($this->db, 'SELECT * FROM banners WHERE archived_at IS NULL', 'SELECT COUNT(*) FROM banners WHERE archived_at IS NULL', [], 'sort_order, id DESC', $page, $perPage, fn ($b) => self::present($b, true));
    }

    public function create(AuthContext $a, array $v): array
    {
        $type = $v['action_type'] ?? 'none';
        $value = $this->validateAction($type, $v['action_value'] ?? null);
        if (!empty($v['image_file_id'])) {
            $this->files->assertPublicImage($v['image_file_id']);
        }
        $now = Clock::db();
        $id = $this->db->insert('banners', [
            'public_id' => Uuid::v4(), 'title' => $v['title'], 'description' => $v['description'] ?? null, 'image_file_id' => $v['image_file_id'] ?? null,
            'action_type' => $type, 'action_value' => $value, 'starts_at' => $v['starts_at'] ?? null, 'ends_at' => $v['ends_at'] ?? null,
            'sort_order' => $v['sort_order'] ?? 0, 'active' => 1, 'created_by' => $a->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->log('banners.created', 'banner', $id, null, $v);
        return self::present($this->db->one('SELECT * FROM banners WHERE id = ?', [$id]), true);
    }

    public function update(string $publicId, array $v): array
    {
        $b = $this->db->one('SELECT * FROM banners WHERE public_id = ?', [$publicId]) ?? throw ApiException::notFound();
        if (array_key_exists('action_type', $v) || array_key_exists('action_value', $v)) {
            $type = $v['action_type'] ?? $b['action_type'];
            $v['action_type'] = $type;
            $v['action_value'] = $this->validateAction($type, $v['action_value'] ?? $b['action_value']);
        }
        if (!empty($v['image_file_id'])) {
            $this->files->assertPublicImage($v['image_file_id']);
        }
        if (isset($v['active'])) {
            $v['active'] = $v['active'] ? 1 : 0;
        }
        $v['updated_at'] = Clock::db();
        $this->db->update('banners', $v, 'id = ?', [$b['id']]);
        $this->audit->log('banners.updated', 'banner', $b['id'], array_intersect_key($b, $v), $v);
        return self::present($this->db->one('SELECT * FROM banners WHERE id = ?', [$b['id']]), true);
    }

    public function archive(string $publicId): void
    {
        $b = $this->db->one('SELECT * FROM banners WHERE public_id = ?', [$publicId]) ?? throw ApiException::notFound();
        $this->db->update('banners', ['archived_at' => Clock::db(), 'active' => 0], 'id = ?', [$b['id']]);
        $this->audit->log('banners.archived', 'banner', $b['id']);
    }
}
