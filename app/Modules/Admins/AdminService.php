<?php

declare(strict_types=1);

namespace App\Modules\Admins;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Modules\Auth\AdminAuthService;
use App\Modules\Sessions\TokenService;
use App\Repositories\AdminRepository;
use App\Services\AuditService;
use App\Services\Mail\MailerInterface;
use App\Support\Paginator;
use App\Support\Random;
use App\Support\Uuid;

/**
 * Owner-only Admin account management. Initial credentials are random and
 * delivered by SMTP only; the plaintext password is never stored or logged.
 * The Owner account can never be modified through these operations.
 */
final class AdminService
{
    public function __construct(
        private readonly Database $db,
        private readonly AdminRepository $admins,
        private readonly MailerInterface $mailer,
        private readonly TokenService $tokens,
        private readonly AuditService $audit,
    ) {
    }

    public function present(array $a): array
    {
        $role = $a['role_id'] ? $this->db->one('SELECT id, name, slug FROM roles WHERE id = ?', [$a['role_id']]) : null;
        return [
            'id' => $a['public_id'],
            'username' => $a['username'],
            'email' => $a['email'],
            'type' => (int) $a['is_owner'] === 1 ? 'owner' : 'admin',
            'status' => $a['status'],
            'role' => $role ? ['id' => (int) $role['id'], 'name' => $role['name'], 'slug' => $role['slug']] : null,
            'permissions' => $this->admins->permissions($a),
            'must_change_password' => (bool) $a['must_change_password'],
            'last_login_at' => Clock::iso($a['last_login_at']),
            'created_at' => Clock::iso($a['created_at']),
        ];
    }

    public function list(int $page, int $perPage, ?string $status): array
    {
        $w = 'is_owner = 0' . ($status ? ' AND status = ?' : '');
        $p = $status ? [$status] : [];
        return Paginator::paginate($this->db, "SELECT * FROM admins WHERE $w", "SELECT COUNT(*) FROM admins WHERE $w", $p, 'id DESC', $page, $perPage, fn ($a) => $this->present($a));
    }

    public function findTarget(string $publicId): array
    {
        $a = $this->admins->findByPublicId($publicId) ?? throw ApiException::notFound();
        if ((int) $a['is_owner'] === 1) {
            throw ApiException::forbidden('admins.cannot_modify_owner');
        }
        return $a;
    }

    private function assertRole(?int $roleId): void
    {
        if ($roleId !== null && !$this->db->value('SELECT 1 FROM roles WHERE id = ?', [$roleId])) {
            throw \App\Core\ValidationException::field('role_id', 'validation.in');
        }
    }

    public function create(AuthContext $owner, string $email, ?int $roleId): array
    {
        $this->assertRole($roleId);
        $email = strtolower(trim($email));
        if ($this->db->value('SELECT 1 FROM admins WHERE email = ?', [$email])) {
            throw ApiException::conflict('admins.email_taken');
        }
        $password = Random::password(16);
        $id = $this->db->transaction(function () use ($owner, $email, $roleId, $password) {
            $username = null;
            for ($i = 0; $i < 10; $i++) {
                $candidate = 'adm_' . Random::string(8);
                if (!$this->db->value('SELECT 1 FROM admins WHERE username = ?', [$candidate])) {
                    $username = $candidate;
                    break;
                }
            }
            if ($username === null) {
                throw new \RuntimeException('could not allocate admin username');
            }
            $now = Clock::db();
            $id = $this->db->insert('admins', [
                'public_id' => Uuid::v4(),
                'username' => $username,
                'email' => $email,
                'password_hash' => AdminAuthService::hashPassword($password),
                'is_owner' => 0,
                'owner_flag' => null,
                'role_id' => $roleId,
                'status' => 'active',
                'must_change_password' => 1,
                'created_by' => $owner->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            // Deliver credentials inside the transaction: if SMTP fails, the account is not created.
            try {
                $this->mailer->send($email, __('admins.credentials_subject'), __('admins.credentials_body', ['username' => $username, 'password' => $password]));
            } catch (\Throwable) {
                throw new ApiException('errors.mail_failed', 503, [], [], 'mail_failed');
            }
            $this->audit->log('owner.admin_created', 'admin', $id, null, ['username' => $username, 'email' => $email, 'role_id' => $roleId]);
            return $id;
        });
        unset($password);
        return $this->present($this->admins->find($id));
    }

    public function update(AuthContext $owner, array $target, array $changes): array
    {
        if (array_key_exists('role_id', $changes)) {
            $this->assertRole($changes['role_id']);
        }
        $changes['updated_at'] = Clock::db();
        $this->db->update('admins', $changes, 'id = ?', [$target['id']]);
        $this->audit->log('owner.admin_updated', 'admin', $target['id'], ['role_id' => $target['role_id']], array_diff_key($changes, ['updated_at' => 1]));
        return $this->present($this->admins->find((int) $target['id']));
    }

    public function setStatus(AuthContext $owner, array $target, string $status): array
    {
        $this->db->update('admins', ['status' => $status, 'updated_at' => Clock::db()], 'id = ?', [$target['id']]);
        if ($status === 'disabled') {
            $this->tokens->revokeAll('admin', (int) $target['id'], 'admin_disabled', 'owner', $owner->id);
        }
        $this->audit->log('owner.admin_' . ($status === 'disabled' ? 'disabled' : 'enabled'), 'admin', $target['id'], ['status' => $target['status']], ['status' => $status]);
        return $this->present($this->admins->find((int) $target['id']));
    }

    /** Owner-issued temporary password; forces change on next login; revokes sessions. */
    public function resetPassword(AuthContext $owner, array $target): void
    {
        $password = Random::password(16);
        $this->db->transaction(function () use ($owner, $target, $password) {
            $this->db->update('admins', [
                'password_hash' => AdminAuthService::hashPassword($password),
                'must_change_password' => 1,
                'updated_at' => Clock::db(),
            ], 'id = ?', [$target['id']]);
            try {
                $this->mailer->send($target['email'], __('admins.reset_subject'), __('admins.reset_body', ['username' => $target['username'], 'password' => $password]));
            } catch (\Throwable) {
                throw new ApiException('errors.mail_failed', 503, [], [], 'mail_failed');
            }
        });
        $this->tokens->revokeAll('admin', (int) $target['id'], 'password_reset_by_owner', 'owner', $owner->id);
        $this->audit->log('owner.admin_password_reset', 'admin', $target['id']);
    }
}
