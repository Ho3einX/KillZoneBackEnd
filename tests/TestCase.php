<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Database\Seeder;
use App\Services\Mail\ArrayMailer;
use App\Services\SettingsService;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected App $app;
    protected Database $db;

    protected function setUp(): void
    {
        parent::setUp();
        Clock::unfreeze();
        ArrayMailer::reset();
        $this->app = self::makeApp();
        $this->db = $this->app->get(Database::class);
        $this->resetDatabase();
        (new Seeder($this->db))->run();
        $this->app->get(SettingsService::class)->flush();
    }

    protected function tearDown(): void
    {
        Clock::unfreeze();
        parent::tearDown();
    }

    public static function config(): Config
    {
        return new Config(require __DIR__ . '/config.testing.php');
    }

    public static function makeApp(): App
    {
        return new App(self::config());
    }

    private function resetDatabase(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->db->column('SHOW TABLES') as $t) {
            if ($t !== 'schema_migrations') {
                $pdo->exec('TRUNCATE TABLE `' . $t . '`');
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    protected function setting(string $group, array $values): void
    {
        $s = $this->app->get(SettingsService::class);
        $s->setGroup($group, $values);
        $s->flush();
    }

    /** Perform an in-process API call. */
    protected function call(string $method, string $path, array $body = [], ?string $token = null, array $headers = [], array $server = [], array $files = []): Response
    {
        $h = array_change_key_case($headers, CASE_LOWER);
        if ($token !== null) {
            $h['authorization'] = 'Bearer ' . $token;
        }
        $query = [];
        if (str_contains($path, '?')) {
            [$path, $qs] = explode('?', $path, 2);
            parse_str($qs, $query);
        }
        $h['content-type'] = $h['content-type'] ?? 'application/json';
        $raw = $body ? json_encode($body) : '';
        $server = $server + ['REMOTE_ADDR' => '203.0.113.10'];
        $req = new Request(strtoupper($method), $path, $query, $method === 'GET' ? [] : $body, $h, $files, $server, $raw);
        $this->app->get(SettingsService::class)->flush();
        $res = $this->app->handle($req);
        if (getenv('KZ_DOCS_CAPTURE')) {
            DocsCapture::record($this->app, strtoupper($method), $path, $method === 'GET' ? $query : $body, $res);
        }
        return $res;
    }

    protected function json(Response $r): array
    {
        return $r->json();
    }

    protected function assertStatus(int $expected, Response $r): void
    {
        $this->assertSame($expected, $r->status, 'Unexpected status. Body: ' . json_encode($r->payload, JSON_UNESCAPED_UNICODE));
    }

    protected function assertPersian(string $s): void
    {
        $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $s, 'Message is not Persian: ' . $s);
    }

    protected function idem(): array
    {
        return ['Idempotency-Key' => 'k' . bin2hex(random_bytes(8))];
    }
}
