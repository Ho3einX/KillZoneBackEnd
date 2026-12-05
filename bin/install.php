<?php

declare(strict_types=1);

/**
 * Secure CLI installer:  php bin/install.php
 * - applies migrations and catalog seeds;
 * - creates the single Owner from OWNER_USERNAME / OWNER_PASSWORD / OWNER_EMAIL in .env
 *   (or prompts interactively). Remove those values from .env afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$config = \App\Core\Config::fromFile(KZ_ROOT . '/config.php');
$app = new \App\Core\App($config);
$installer = $app->get(\App\Modules\Owner\InstallService::class);

$out = static fn (string $l) => fwrite(STDOUT, $l . PHP_EOL);
$ask = static function (string $q, bool $hidden = false): string {
    fwrite(STDOUT, $q);
    if ($hidden && DIRECTORY_SEPARATOR === '/') {
        system('stty -echo');
    }
    $v = trim((string) fgets(STDIN));
    if ($hidden && DIRECTORY_SEPARATOR === '/') {
        system('stty echo');
        fwrite(STDOUT, PHP_EOL);
    }
    return $v;
};

if (strlen((string) $config->get('app.key')) < 40) {
    $out('ERROR: set APP_KEY first, e.g.: php -r "echo \'base64:\'.base64_encode(random_bytes(32)).PHP_EOL;"');
    exit(1);
}

$applied = $installer->migrate();
$out(count($applied) . ' migration(s) applied; catalog seeds ensured.');

if ($installer->installed()) {
    $out('Owner already exists - nothing else to do.');
    exit(0);
}

$username = (string) ($config->get('install.owner_username') ?: $ask('Owner username: '));
$email = (string) ($config->get('install.owner_email') ?: $ask('Owner email: '));
$password = (string) ($config->get('install.owner_password') ?: $ask('Owner password (min 12 chars, letters + digits): ', true));

try {
    $res = $installer->createOwner($username, $password, $email);
    $out('Owner created: ' . $res['owner_username']);
    $out('IMPORTANT: remove OWNER_PASSWORD (and INSTALL_TOKEN) from .env now.');
} catch (\App\Core\ApiException $e) {
    $out('ERROR: ' . \App\Core\Lang::get($e->messageKey, $e->params) . ' ' . json_encode($e->errors, JSON_UNESCAPED_UNICODE));
    exit(1);
}
