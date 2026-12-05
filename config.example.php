<?php

/**
 * KILLZONE static configuration. Copy to config.php (outside public/) and fill
 * values here or in .env. NEVER commit config.php or .env. Placeholder values only.
 */

use App\Core\Env;

Env::load(__DIR__ . '/.env');

return [
    'app' => [
        'env' => Env::get('APP_ENV', 'production'),            // production | development | testing
        'url' => Env::get('APP_URL', 'https://api.example.com'),
        // 32+ random bytes, e.g. php -r "echo 'base64:'.base64_encode(random_bytes(32));"
        'key' => Env::get('APP_KEY', ''),
        'base_path' => Env::get('APP_BASE_PATH', ''),           // e.g. "/killzone" if served from a sub-folder
    ],
    'db' => [
        'host' => Env::get('DB_HOST', 'localhost'),
        'port' => (int) Env::get('DB_PORT', 3306),
        'database' => Env::get('DB_DATABASE', 'killzone'),
        'username' => Env::get('DB_USERNAME', 'killzone_user'),
        'password' => Env::get('DB_PASSWORD', ''),
        'socket' => Env::get('DB_SOCKET', null),
    ],
    'paths' => [
        'logs' => __DIR__ . '/storage/logs',
        'uploads' => __DIR__ . '/storage/uploads',
        'private' => __DIR__ . '/storage/private',
        'backups' => __DIR__ . '/storage/backups',
    ],
    'log' => ['level' => Env::get('LOG_LEVEL', 'info')],
    'security' => [
        'require_https' => (bool) Env::get('REQUIRE_HTTPS', true),
        'hsts' => true,
        // Only these proxy addresses/CIDRs may supply X-Forwarded-For (e.g. your CDN ranges). Empty = trust none.
        'trusted_proxies' => array_filter(array_map('trim', explode(',', (string) Env::get('TRUSTED_PROXIES', '')))),
        'forwarded_header' => Env::get('FORWARDED_HEADER', 'x-forwarded-for'),
        'max_body_bytes' => 1048576,
        'max_upload_body_bytes' => 8388608,
    ],
    'cors' => [
        // Exact origins allowed for browser clients (web admin panel). The Android app does not need CORS.
        'allowed_origins' => array_filter(array_map('trim', explode(',', (string) Env::get('CORS_ALLOWED_ORIGINS', '')))),
    ],
    'mail' => [
        'driver' => Env::get('MAIL_DRIVER', 'smtp'),            // smtp | log (dev only) | array (tests)
        'smtp' => [
            'host' => Env::get('SMTP_HOST', null),
            'port' => Env::get('SMTP_PORT', null) !== null ? (int) Env::get('SMTP_PORT') : null,
            'encryption' => Env::get('SMTP_ENCRYPTION', null),  // tls | ssl
            'username' => Env::get('SMTP_USERNAME', null),
            'password' => Env::get('SMTP_PASSWORD', null),
            'from_email' => Env::get('SMTP_FROM_EMAIL', null),
            'from_name' => Env::get('SMTP_FROM_NAME', 'KILLZONE'),
        ],
    ],
    'firebase' => [
        'project_id' => Env::get('FIREBASE_PROJECT_ID', null),
        // Absolute path OUTSIDE public/, e.g. /home/account/killzone/storage/private/firebase.json
        'credentials_path' => Env::get('FIREBASE_CREDENTIALS_PATH', null),
    ],
    'cron' => [
        // Secret for the optional HTTP cron trigger (X-Cron-Token header). CLI cron needs no token.
        'http_token' => Env::get('CRON_HTTP_TOKEN', ''),
    ],
    'install' => [
        // One-time token for the web installer (POST /api/v1/install). Remove after installation.
        'token' => Env::get('INSTALL_TOKEN', ''),
        // Initial Owner for CLI install (bin/install.php). Remove from .env after installation.
        'owner_username' => Env::get('OWNER_USERNAME', ''),
        'owner_password' => Env::get('OWNER_PASSWORD', ''),
        'owner_email' => Env::get('OWNER_EMAIL', ''),
    ],
];
