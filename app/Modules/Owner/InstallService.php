<?php

declare(strict_types=1);

namespace App\Modules\Owner;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Database\Migrator;
use App\Database\Seeder;
use App\Modules\Auth\AdminAuthService;
use App\Services\AuditService;
use App\Support\Uuid;

/**
 * Secure installation: runs migrations and catalog seeds, then creates the single
 * Owner from credentials supplied privately (CLI/config or one-time web token).
 * Refuses to run once an Owner exists. No default password is ever shipped.
 */
final class InstallService
{
    public function __construct(private readonly Database $db, private readonly Config $config, private readonly AuditService $audit)
    {
    }

    public function lockFile(): string
    {
        return $this->config->get('paths.private', KZ_ROOT . '/storage/private') . '/installed.lock';
    }

    public function installed(): bool
    {
        if (is_file($this->lockFile())) {
            return true;
        }
        try {
            return (bool) $this->db->value('SELECT 1 FROM admins WHERE is_owner = 1 LIMIT 1');
        } catch (\PDOException) {
            return false;
        }
    }

    public function migrate(): array
    {
        $applied = (new Migrator($this->db, KZ_ROOT . '/database/migrations'))->migrate();
        (new Seeder($this->db))->run();
        return $applied;
    }

    public function createOwner(string $username, string $password, string $email): array
    {
        $username = strtolower(trim($username));
        if (!preg_match('/^[a-z0-9_.-]{4,64}$/', $username)) {
            throw \App\Core\ValidationException::field('username', 'validation.regex');
        }
        if (mb_strlen($password) < 12 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            throw \App\Core\ValidationException::field('password', 'validation.password_weak');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw \App\Core\ValidationException::field('email', 'validation.email');
        }
        $id = $this->db->transaction(function () use ($username, $password, $email) {
            if ($this->db->value('SELECT 1 FROM admins WHERE is_owner = 1')) {
                throw ApiException::conflict('admins.owner_exists');
            }
            $now = Clock::db();
            return $this->db->insert('admins', [
                'public_id' => Uuid::v4(), 'username' => $username, 'email' => strtolower($email),
                'password_hash' => AdminAuthService::hashPassword($password), 'is_owner' => 1, 'owner_flag' => 1,
                'role_id' => null, 'status' => 'active', 'must_change_password' => 0,
                'password_changed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        });
        @file_put_contents($this->lockFile(), Clock::now()->format(DATE_ATOM));
        $this->audit->log('install.owner_created', 'admin', $id, null, ['username' => $username], [], 'system', null);
        return ['owner_username' => $username];
    }

    /** Web installer guarded by a one-time token from private configuration. */
    public function webInstall(string $token, string $username, string $password, string $email): array
    {
        $expected = (string) $this->config->get('install.token', '');
        if ($expected === '' || strlen($expected) < 16 || !hash_equals($expected, $token)) {
            throw new ApiException('errors.install_token_invalid', 403, [], [], 'install_token_invalid');
        }
        if ($this->installed()) {
            throw ApiException::conflict('errors.already_installed');
        }
        $applied = $this->migrate();
        return $this->createOwner($username, $password, $email) + ['migrations_applied' => count($applied)];
    }
}
