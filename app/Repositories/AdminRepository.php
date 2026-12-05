<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

final class AdminRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id, bool $forUpdate = false): ?array
    {
        return $this->db->one('SELECT * FROM admins WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
    }

    public function findByPublicId(string $publicId): ?array
    {
        return $this->db->one('SELECT * FROM admins WHERE public_id = ?', [$publicId]);
    }

    public function findByUsername(string $username): ?array
    {
        return $this->db->one('SELECT * FROM admins WHERE username = ?', [$username]);
    }

    public function owner(): ?array
    {
        return $this->db->one('SELECT * FROM admins WHERE is_owner = 1 LIMIT 1');
    }

    /** Permission codes granted to an admin through its role. */
    public function permissions(array $admin): array
    {
        if ((int) $admin['is_owner'] === 1) {
            return $this->db->column('SELECT code FROM permissions ORDER BY code');
        }
        if (empty($admin['role_id'])) {
            return [];
        }
        return $this->db->column(
            'SELECT rp.permission_code FROM role_permissions rp JOIN permissions p ON p.code = rp.permission_code
             WHERE rp.role_id = ? AND p.owner_only = 0 ORDER BY rp.permission_code',
            [(int) $admin['role_id']]
        );
    }
}
