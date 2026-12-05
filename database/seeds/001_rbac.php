<?php

// Permission catalog, built-in roles and restriction catalog (safe, idempotent).

use App\Core\Clock;
use App\Core\Database;
use App\Modules\Admins\PermissionCatalog;

return static function (Database $db, bool $demo): void {
    foreach (PermissionCatalog::PERMISSIONS as $code => [$module, $ownerOnly]) {
        $db->run(
            'INSERT INTO permissions (code, module, owner_only) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE module = VALUES(module), owner_only = VALUES(owner_only)',
            [$code, $module, $ownerOnly ? 1 : 0]
        );
    }
    $now = Clock::db();
    foreach (PermissionCatalog::BUILTIN_ROLES as $slug => [$name, $perms]) {
        $id = $db->value('SELECT id FROM roles WHERE slug = ?', [$slug]);
        if (!$id) {
            $id = $db->insert('roles', ['name' => $name, 'slug' => $slug, 'description' => null, 'is_builtin' => 1, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($perms as $p) {
                $db->run('INSERT IGNORE INTO role_permissions (role_id, permission_code) VALUES (?, ?)', [$id, $p]);
            }
        }
    }
    foreach (PermissionCatalog::RESTRICTION_TYPES as $code) {
        $db->run('INSERT IGNORE INTO restriction_types (code, active, created_at) VALUES (?, 1, ?)', [$code, $now]);
    }
};
