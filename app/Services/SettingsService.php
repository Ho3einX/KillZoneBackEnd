<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Support\Crypto;

/**
 * Runtime settings: defaults (app/Config/defaults.php) overlaid with Owner
 * overrides stored per group in the `settings` table. Secret values are
 * encrypted at rest and never returned to clients.
 */
final class SettingsService
{
    public const SECRET_KEYS = ['smtp.password'];
    /** Groups that only the Owner may change and that require password confirmation. */
    public const SENSITIVE_GROUPS = ['modules', 'maintenance', 'otp', 'auth', 'sessions', 'admin_security', 'ip_protection', 'rate_limits', 'wallet', 'deposits', 'fees', 'smtp', 'firebase', 'seasons', 'retention'];

    private ?array $cache = null;
    private array $defaults;

    public function __construct(private readonly Database $db, private readonly Crypto $crypto, Config $config)
    {
        $this->defaults = require dirname(__DIR__) . '/Config/defaults.php';
        // File configuration may seed SMTP / Firebase values (kept outside the web root).
        foreach (['host', 'port', 'encryption', 'username', 'password', 'from_email', 'from_name'] as $k) {
            if ($config->get('mail.smtp.' . $k) !== null) {
                $this->defaults['smtp'][$k] = $config->get('mail.smtp.' . $k);
            }
        }
        foreach (['project_id', 'credentials_path'] as $k) {
            if ($config->get('firebase.' . $k) !== null) {
                $this->defaults['firebase'][$k] = $config->get('firebase.' . $k);
            }
        }
    }

    public function defaults(): array
    {
        return $this->defaults;
    }

    public function groups(): array
    {
        return array_keys($this->defaults);
    }

    private function load(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $all = $this->defaults;
        try {
            $rows = $this->db->all('SELECT group_name, value_json FROM settings');
        } catch (\PDOException) {
            $rows = []; // before installation
        }
        foreach ($rows as $row) {
            $g = $row['group_name'];
            $v = json_decode($row['value_json'], true);
            if (is_array($v) && isset($all[$g])) {
                foreach ($v as $k => $val) {
                    if (in_array("$g.$k", self::SECRET_KEYS, true) && is_string($val)) {
                        $val = $this->crypto->decrypt($val);
                    }
                    $all[$g][$k] = $val;
                }
            }
        }
        return $this->cache = $all;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->load();
        foreach (explode('.', $key) as $seg) {
            if (!is_array($node) || !array_key_exists($seg, $node)) {
                return $default;
            }
            $node = $node[$seg];
        }
        return $node;
    }

    public function int(string $key): int
    {
        return (int) $this->get($key, 0);
    }

    public function bool(string $key): bool
    {
        return (bool) $this->get($key, false);
    }

    public function group(string $group, bool $maskSecrets = true): array
    {
        $g = $this->load()[$group] ?? [];
        if ($maskSecrets) {
            foreach ($g as $k => $v) {
                if (in_array("$group.$k", self::SECRET_KEYS, true)) {
                    $g[$k] = $v ? '********' : null;
                }
            }
        }
        return $g;
    }

    public function moduleEnabled(string $module): bool
    {
        return (bool) $this->get('modules.' . $module, false);
    }

    /** Persist overrides for one group (keys must exist in defaults). */
    public function setGroup(string $group, array $values, ?int $actorId = null): void
    {
        $existing = $this->db->one('SELECT value_json FROM settings WHERE group_name = ?', [$group]);
        $current = $existing ? (json_decode($existing['value_json'], true) ?: []) : [];
        foreach ($values as $k => $v) {
            if (in_array("$group.$k", self::SECRET_KEYS, true) && is_string($v) && $v !== '') {
                $v = $this->crypto->encrypt($v);
            }
            $current[$k] = $v;
        }
        $json = json_encode($current, JSON_UNESCAPED_UNICODE);
        $this->db->run(
            'INSERT INTO settings (group_name, value_json, updated_by, updated_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            [$group, $json, $actorId, Clock::db()]
        );
        $this->cache = null;
        \App\Modules\Users\AvatarFrames::reset();
    }

    public function flush(): void
    {
        $this->cache = null;
    }
}
