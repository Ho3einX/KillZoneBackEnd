<?php

/**
 * Test configuration. Uses a dedicated MySQL/MariaDB database that is wiped
 * on every run. Override with environment variables KZ_TEST_DB_*.
 * A tests/config.testing.local.php (git-ignored) may return overrides.
 */

$cfg = [
    'app' => [
        'env' => 'testing',
        'url' => 'http://localhost',
        'key' => 'base64:' . base64_encode(str_repeat('k', 32)),
        'base_path' => '',
    ],
    'db' => [
        'host' => getenv('KZ_TEST_DB_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('KZ_TEST_DB_PORT') ?: 3306),
        'database' => getenv('KZ_TEST_DB_DATABASE') ?: 'killzone_test',
        'username' => getenv('KZ_TEST_DB_USERNAME') ?: 'kz',
        'password' => getenv('KZ_TEST_DB_PASSWORD') !== false ? getenv('KZ_TEST_DB_PASSWORD') : 'kzpass',
    ],
    'paths' => [
        'logs' => sys_get_temp_dir() . '/kz-test/logs',
        'uploads' => sys_get_temp_dir() . '/kz-test/uploads',
        'private' => sys_get_temp_dir() . '/kz-test/private',
        'backups' => sys_get_temp_dir() . '/kz-test/backups',
    ],
    'log' => ['level' => 'debug'],
    'security' => [
        'require_https' => false,
        'trusted_proxies' => ['10.0.0.1'],
        'max_body_bytes' => 1048576,
        'max_upload_body_bytes' => 8388608,
    ],
    'cors' => ['allowed_origins' => ['https://admin.example.test']],
    'mail' => ['driver' => 'array'],
    'firebase' => ['project_id' => null, 'credentials_path' => null],
    'cron' => ['http_token' => 'test-cron-token-0123456789'],
    'install' => ['token' => 'test-install-token-0123456789', 'owner_username' => '', 'owner_password' => '', 'owner_email' => ''],
    'uploads' => ['allow_non_http_upload' => true],
];

$local = __DIR__ . '/config.testing.local.php';
if (is_file($local)) {
    $cfg = array_replace_recursive($cfg, require $local);
}
return $cfg;
