<?php

declare(strict_types=1);

namespace App\Modules\AppUpdates;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Core\ValidationException;
use App\Services\AuditService;
use App\Support\Paginator;
use App\Support\UrlRules;
use App\Support\Uuid;

/**
 * Mobile app releases for the in-app updater. A client sends its platform and
 * build number; it gets the newest published build, whether installing it is
 * mandatory, and the notes of every release it skipped.
 *
 * An update is mandatory when the newest build sets min_supported_build above
 * the caller's build, or when any skipped release is flagged is_mandatory.
 */
final class AppUpdateService
{
    /** Most skipped releases listed in the changelog. */
    private const CHANGELOG_LIMIT = 20;

    public function __construct(private readonly Database $db, private readonly AuditService $audit)
    {
    }

    public static function present(array $a, bool $staff = false): array
    {
        $o = [
            'id' => $a['public_id'],
            'platform' => $a['platform'],
            'version_name' => $a['version_name'],
            'build_number' => (int) $a['build_number'],
            'min_supported_build' => $a['min_supported_build'] !== null ? (int) $a['min_supported_build'] : null,
            'is_mandatory' => (bool) $a['is_mandatory'],
            'title' => $a['title'],
            'release_notes' => $a['release_notes'],
            'download_url' => $a['download_url'],
            'file_size' => $a['file_size'] !== null ? (int) $a['file_size'] : null,
            'sha256' => $a['sha256'],
            'published_at' => Clock::iso($a['published_at']),
        ];
        if ($staff) {
            $o += ['published' => (bool) $a['published'], 'archived_at' => Clock::iso($a['archived_at']), 'created_at' => Clock::iso($a['created_at']), 'updated_at' => Clock::iso($a['updated_at'])];
        }
        return $o;
    }

    public function check(string $platform, int $build): array
    {
        $live = 'platform = ? AND published = 1 AND archived_at IS NULL';
        $latest = $this->db->one("SELECT * FROM app_releases WHERE $live ORDER BY build_number DESC LIMIT 1", [$platform]);
        if ($latest === null || (int) $latest['build_number'] <= $build) {
            return ['update_available' => false, 'mandatory' => false, 'current_build' => $build, 'latest' => $latest ? self::present($latest) : null, 'changelog' => []];
        }
        $skipped = $this->db->all(
            "SELECT * FROM app_releases WHERE $live AND build_number > ? ORDER BY build_number DESC LIMIT " . self::CHANGELOG_LIMIT,
            [$platform, $build]
        );
        $mandatoryInSkipped = (bool) $this->db->value("SELECT 1 FROM app_releases WHERE $live AND build_number > ? AND is_mandatory = 1 LIMIT 1", [$platform, $build]);
        $belowMinimum = $latest['min_supported_build'] !== null && $build < (int) $latest['min_supported_build'];
        return [
            'update_available' => true,
            'mandatory' => $mandatoryInSkipped || $belowMinimum,
            'current_build' => $build,
            'latest' => self::present($latest),
            'changelog' => array_map(fn ($a) => [
                'version_name' => $a['version_name'],
                'build_number' => (int) $a['build_number'],
                'title' => $a['title'],
                'release_notes' => $a['release_notes'],
                'is_mandatory' => (bool) $a['is_mandatory'],
                'published_at' => Clock::iso($a['published_at']),
            ], $skipped),
        ];
    }

    public function list(?string $platform, int $page, int $perPage): array
    {
        $where = 'archived_at IS NULL' . ($platform !== null ? ' AND platform = ?' : '');
        $p = $platform !== null ? [$platform] : [];
        return Paginator::paginate($this->db, "SELECT * FROM app_releases WHERE $where", "SELECT COUNT(*) FROM app_releases WHERE $where", $p, 'build_number DESC', $page, $perPage, fn ($a) => self::present($a, true));
    }

    public function create(AuthContext $a, array $v): array
    {
        $this->assertHttps($v['download_url'] ?? '');
        $platform = $v['platform'] ?? 'android';
        if ($this->db->value('SELECT 1 FROM app_releases WHERE platform = ? AND build_number = ?', [$platform, (int) $v['build_number']])) {
            throw ApiException::conflict('app_updates.build_exists');
        }
        $this->assertMinimum($v['min_supported_build'] ?? null, (int) $v['build_number']);
        $now = Clock::db();
        $published = !array_key_exists('published', $v) || $v['published'];
        try {
            $id = $this->db->insert('app_releases', [
                'public_id' => Uuid::v4(), 'platform' => $platform, 'version_name' => $v['version_name'], 'build_number' => (int) $v['build_number'],
                'min_supported_build' => isset($v['min_supported_build']) ? (int) $v['min_supported_build'] : null, 'is_mandatory' => !empty($v['is_mandatory']) ? 1 : 0,
                'title' => $v['title'] ?? null, 'release_notes' => $v['release_notes'], 'download_url' => $v['download_url'],
                'file_size' => isset($v['file_size']) ? (int) $v['file_size'] : null, 'sha256' => isset($v['sha256']) ? strtolower($v['sha256']) : null,
                'published' => $published ? 1 : 0, 'published_at' => $published ? $now : null,
                'created_by' => $a->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            if (Database::isDuplicateKey($e)) {
                throw ApiException::conflict('app_updates.build_exists');
            }
            throw $e;
        }
        $this->audit->log('app_releases.created', 'app_release', $id, null, $v);
        return self::present($this->db->one('SELECT * FROM app_releases WHERE id = ?', [$id]), true);
    }

    public function update(string $publicId, array $v): array
    {
        $a = $this->db->one('SELECT * FROM app_releases WHERE public_id = ? AND archived_at IS NULL', [$publicId]) ?? throw ApiException::notFound();
        if (isset($v['download_url'])) {
            $this->assertHttps($v['download_url']);
        }
        if (array_key_exists('min_supported_build', $v)) {
            $this->assertMinimum($v['min_supported_build'], (int) $a['build_number']);
        }
        foreach (['is_mandatory', 'published'] as $flag) {
            if (array_key_exists($flag, $v)) {
                $v[$flag] = $v[$flag] ? 1 : 0;
            }
        }
        if (isset($v['sha256'])) {
            $v['sha256'] = strtolower($v['sha256']);
        }
        if (($v['published'] ?? null) === 1 && $a['published_at'] === null) {
            $v['published_at'] = Clock::db();
        }
        $v['updated_at'] = Clock::db();
        $this->db->update('app_releases', $v, 'id = ?', [$a['id']]);
        $this->audit->log('app_releases.updated', 'app_release', $a['id'], array_intersect_key($a, $v), $v);
        return self::present($this->db->one('SELECT * FROM app_releases WHERE id = ?', [$a['id']]), true);
    }

    public function archive(string $publicId): void
    {
        $a = $this->db->one('SELECT * FROM app_releases WHERE public_id = ? AND archived_at IS NULL', [$publicId]) ?? throw ApiException::notFound();
        $this->db->update('app_releases', ['archived_at' => Clock::db(), 'published' => 0], 'id = ?', [$a['id']]);
        $this->audit->log('app_releases.archived', 'app_release', $a['id']);
    }

    /** The APK is fetched by the installer outside the pinned API channel, so only https is accepted. */
    private function assertHttps(string $url): void
    {
        if (!UrlRules::isSafeUrl($url, ['https'])) {
            throw ValidationException::field('download_url', 'validation.url');
        }
    }

    /** A release cannot demand a minimum newer than itself. */
    private function assertMinimum(mixed $min, int $build): void
    {
        if ($min !== null && (int) $min > $build) {
            throw ValidationException::field('min_supported_build', 'validation.max', ['max' => $build]);
        }
    }
}
