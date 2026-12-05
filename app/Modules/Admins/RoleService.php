<?php

declare(strict_types=1);

namespace App\Modules\Admins;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Core\ValidationException;
use App\Services\AuditService;

/** Owner-managed roles with granular permissions (built-in roles cannot be deleted). */
final class RoleService
{
    public function __construct(private readonly Database $db, private readonly AuditService $audit)
    {
    }

    public function permissionCatalog(): array
    {
        return array_map(fn ($r) => ['code' => $r['code'], 'module' => $r['module'], 'owner_only' => (bool) $r['owner_only']], $this->db->all('SELECT * FROM permissions ORDER BY module, code'));
    }

    public function present(array $role): array
    {
        return [
            'id' => (int) $role['id'],
            'name' => $role['name'],
            'slug' => $role['slug'],
            'description' => $role['description'],
            'is_builtin' => (bool) $role['is_builtin'],
            'permissions' => $this->db->column('SELECT permission_code FROM role_permissions WHERE role_id = ? ORDER BY permission_code', [$role['id']]),
            'admins_count' => (int) $this->db->value('SELECT COUNT(*) FROM admins WHERE role_id = ?', [$role['id']]),
        ];
    }

    public function list(): array
    {
        return array_map(fn ($r) => $this->present($r), $this->db->all('SELECT * FROM roles ORDER BY is_builtin DESC, name'));
    }

    public function find(int $id): array
    {
        return $this->db->one('SELECT * FROM roles WHERE id = ?', [$id]) ?? throw ApiException::notFound();
    }

    private function validatePermissions(array $codes): array
    {
        $codes = array_values(array_unique(array_map('strval', $codes)));
        if (!$codes) {
            return [];
        }
        $valid = $this->db->column(
            'SELECT code FROM permissions WHERE owner_only = 0 AND code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')',
            $codes
        );
        if (count($valid) !== count($codes)) {
            throw new ValidationException(['permissions' => [__('admins.permission_invalid')]]);
        }
        return $codes;
    }

    public function create(string $name, ?string $description, array $permissions): array
    {
        $perms = $this->validatePermissions($permissions);
        if ($this->db->value('SELECT 1 FROM roles WHERE name = ?', [$name])) {
            throw ApiException::conflict('admins.role_name_taken');
        }
        return $this->db->transaction(function () use ($name, $description, $perms) {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) ?? '', '-') ?: 'role';
            $slug .= '-' . bin2hex(random_bytes(3));
            $now = Clock::db();
            $id = $this->db->insert('roles', ['name' => $name, 'slug' => $slug, 'description' => $description, 'is_builtin' => 0, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($perms as $p) {
                $this->db->insert('role_permissions', ['role_id' => $id, 'permission_code' => $p]);
            }
            $this->audit->log('owner.role_created', 'role', $id, null, ['name' => $name, 'permissions' => $perms]);
            return $this->present($this->find($id));
        });
    }

    public function update(int $id, array $changes): array
    {
        $role = $this->find($id);
        $before = $this->present($role);
        return $this->db->transaction(function () use ($id, $role, $changes, $before) {
            $upd = array_intersect_key($changes, ['name' => 1, 'description' => 1]);
            if (isset($upd['name']) && $this->db->value('SELECT 1 FROM roles WHERE name = ? AND id <> ?', [$upd['name'], $id])) {
                throw ApiException::conflict('admins.role_name_taken');
            }
            if ($upd) {
                $upd['updated_at'] = Clock::db();
                $this->db->update('roles', $upd, 'id = ?', [$id]);
            }
            if (array_key_exists('permissions', $changes)) {
                $perms = $this->validatePermissions((array) $changes['permissions']);
                $this->db->run('DELETE FROM role_permissions WHERE role_id = ?', [$id]);
                foreach ($perms as $p) {
                    $this->db->insert('role_permissions', ['role_id' => $id, 'permission_code' => $p]);
                }
            }
            $after = $this->present($this->find($id));
            $this->audit->log('owner.role_updated', 'role', $id, $before, $after);
            return $after;
        });
    }

    public function delete(int $id): void
    {
        $role = $this->find($id);
        if ((int) $role['is_builtin'] === 1) {
            throw ApiException::unprocessable('admins.role_builtin');
        }
        if ($this->db->value('SELECT 1 FROM admins WHERE role_id = ? LIMIT 1', [$id])) {
            throw ApiException::conflict('admins.role_in_use');
        }
        $before = $this->present($role);
        $this->db->run('DELETE FROM roles WHERE id = ?', [$id]);
        $this->audit->log('owner.role_deleted', 'role', $id, $before, null);
    }
}
