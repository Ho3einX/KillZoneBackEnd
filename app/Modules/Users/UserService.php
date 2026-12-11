<?php

declare(strict_types=1);

namespace App\Modules\Users;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Modules\Sessions\TokenService;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Paginator;

final class UserService
{
    public const STATUSES = ['active', 'temporarily_suspended', 'banned', 'restricted', 'pending_review'];

    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
        private readonly TokenService $tokens,
        private readonly PublicProfileService $publicProfiles,
    ) {
    }

    public function privacyDefaults(): array
    {
        return (array) $this->settings->get('privacy.defaults', []);
    }

    public function me(int $userId): array
    {
        $u = $this->users->find($userId) ?? throw ApiException::notFound();
        return UserPresenter::private($u, $this->privacyDefaults());
    }

    public function updateProfile(int $userId, array $data): array
    {
        $before = $this->users->find($userId);
        $data['updated_at'] = Clock::db();
        $this->users->update($userId, $data);
        $this->audit->log('users.profile_updated', 'user', $userId, array_intersect_key($before, $data), $data);
        return $this->me($userId);
    }

    public function updatePrivacy(int $userId, array $privacy): array
    {
        $u = $this->users->find($userId);
        $current = UserPresenter::privacy($u, $this->privacyDefaults());
        $merged = array_merge($current, array_intersect_key($privacy, $this->privacyDefaults()));
        $this->users->update($userId, ['privacy_json' => json_encode($merged), 'updated_at' => Clock::db()]);
        return $merged;
    }

    public function setAvatar(int $userId, string $avatar): array
    {
        if (!in_array($avatar, (array) $this->settings->get('avatars.allowed', []), true)) {
            throw new \App\Core\ValidationException(['avatar' => [__('users.avatar_invalid')]]);
        }
        $this->users->update($userId, ['avatar' => $avatar, 'updated_at' => Clock::db()]);
        return $this->me($userId);
    }

    public function frames(int $userId): array
    {
        $u = $this->users->find($userId);
        $score = (int) $u['score'];
        $tiers = AvatarFrames::tiers();
        $pos = AvatarFrames::tierPosition($score);
        $unlocked = AvatarFrames::unlockedKeys($score);
        $tier = fn (int $p) => ['order' => $p, 'name' => isset($tiers[$p - 1]) ? $tiers[$p - 1]['name'] : null, 'min_score' => isset($tiers[$p - 1]) ? (int) $tiers[$p - 1]['min_score'] : null];
        return [
            'choice' => $u['avatar_frame'] ?? null ?: AvatarFrames::AUTO,
            'current' => AvatarFrames::forRow($u),
            'tier' => $pos ? $tier($pos) : null,
            'unlocked_count' => count($unlocked),
            'items' => array_map(fn (array $f) => [
                'key' => $f['key'],
                'name' => $f['name'],
                'animated' => $f['animated'],
                'unlocked' => in_array($f['key'], $unlocked, true),
                'unlock_tier' => $tier($f['unlock_tier']),
            ], AvatarFrames::catalog()),
        ];
    }

    public function setFrame(int $userId, string $frame): array
    {
        $u = $this->users->find($userId);
        if ($frame !== AvatarFrames::AUTO && $frame !== AvatarFrames::NONE) {
            if (!in_array($frame, array_column(AvatarFrames::catalog(), 'key'), true)) {
                throw new \App\Core\ValidationException(['frame' => [__('users.frame_invalid')]]);
            }
            if (!in_array($frame, AvatarFrames::unlockedKeys((int) $u['score']), true)) {
                throw ApiException::unprocessable('users.frame_locked', [], 'frame_locked');
            }
        }
        $stored = $frame === AvatarFrames::AUTO ? null : $frame;
        if (($u['avatar_frame'] ?? null) !== $stored) {
            $this->users->update($userId, ['avatar_frame' => $stored, 'updated_at' => Clock::db()]);
            $this->audit->log('users.frame_changed', 'user', $userId, ['avatar_frame' => $u['avatar_frame'] ?? null], ['avatar_frame' => $stored]);
        }
        return $this->frames($userId);
    }

    public function publicProfile(string $publicId): array
    {
        $u = $this->users->findByPublicId($publicId);
        if (!$u || $u['status'] === 'banned') {
            throw ApiException::notFound();
        }
        return $this->publicProfiles->build($u, $this->privacyDefaults());
    }

    // ---- staff --------------------------------------------------------------

    public function search(array $f, int $page, int $perPage): array
    {
        $where = ['1=1'];
        $p = [];
        if (!empty($f['q'])) {
            $q = '%' . addcslashes($f['q'], '%_\\') . '%';
            $where[] = '(display_name LIKE ? OR codm_username LIKE ? OR codm_uid LIKE ? OR email LIKE ? OR phone LIKE ? OR public_id = ?)';
            array_push($p, $q, $q, $q, $q, $q, $f['q']);
        }
        if (!empty($f['status'])) {
            $where[] = 'status = ?';
            $p[] = $f['status'];
        }
        $w = implode(' AND ', $where);
        $order = match ($f['sort'] ?? 'newest') {
            'oldest' => 'id ASC',
            'score' => 'score DESC, id ASC',
            default => 'id DESC',
        };
        return Paginator::paginate($this->db, "SELECT * FROM users WHERE $w", "SELECT COUNT(*) FROM users WHERE $w", $p, $order, $page, $perPage, [UserPresenter::class, 'admin']);
    }

    public function findByPublicIdOrFail(string $publicId): array
    {
        return $this->users->findByPublicId($publicId) ?? throw ApiException::notFound();
    }

    public function changeStatus(AuthContext $actor, array $user, string $status, string $reason, ?string $until): array
    {
        if ($status === 'temporarily_suspended' && $until === null) {
            throw \App\Core\ValidationException::field('ends_at', 'validation.required');
        }
        $this->users->update((int) $user['id'], [
            'status' => $status,
            'status_until' => $status === 'temporarily_suspended' ? $until : null,
            'status_reason' => $reason,
            'updated_at' => Clock::db(),
        ]);
        if (in_array($status, ['banned', 'temporarily_suspended'], true)) {
            $this->tokens->revokeAll('user', (int) $user['id'], 'account_' . $status, $actor->type, $actor->id);
        }
        $this->audit->log('users.status_changed', 'user', $user['id'], ['status' => $user['status']], ['status' => $status, 'until' => $until], ['reason' => $reason]);
        return UserPresenter::admin($this->users->find((int) $user['id']));
    }

    /** Cron: lift expired temporary suspensions. */
    public function expireSuspensions(): int
    {
        return $this->db->run(
            "UPDATE users SET status = 'active', status_until = NULL WHERE status = 'temporarily_suspended' AND status_until IS NOT NULL AND status_until <= ?",
            [Clock::db()]
        )->rowCount();
    }
}
