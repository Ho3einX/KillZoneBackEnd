<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Core\Response;

/**
 * Records one real request/response pair per route while the test suite runs
 * with KZ_DOCS_CAPTURE=1 (composer docs:capture). bin/gen-docs.php uses them as
 * the response examples in api.md / openapi.json, so examples show the exact
 * shapes the code returns. Not used in normal test runs.
 */
final class DocsCapture
{
    private static array $data = [];
    private static bool $registered = false;

    public static function record(App $app, string $method, string $path, array $input, Response $res): void
    {
        if (!is_array($res->payload) || $res->status >= 300) {
            return;
        }
        $key = null;
        foreach ($app->router->routes() as $r) {
            if ($r['method'] === $method && preg_match($r['regex'], $path)) {
                $key = $method . ' ' . $r['pattern'];
                break;
            }
        }
        if ($key === null) {
            return;
        }
        $score = ($res->payload['data'] ?? null) === null ? 0 : 1;
        if (isset(self::$data[$key]) && self::$data[$key]['_score'] >= $score) {
            return;
        }
        self::$data[$key] = ['_score' => $score, 'status' => $res->status, 'request' => self::trim($input), 'response' => self::trim($res->payload)];
        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    private static function trim(mixed $v, int $depth = 0): mixed
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                $v = array_slice($v, 0, 2);
            }
            foreach ($v as $k => $x) {
                $v[$k] = $depth > 8 ? '…' : self::trim($x, $depth + 1);
            }
            return $v;
        }
        if (is_string($v) && mb_strlen($v) > 160) {
            return mb_substr($v, 0, 40) . '…';
        }
        return $v;
    }

    public static function flush(): void
    {
        $file = dirname(__DIR__) . '/docs/examples.json';
        $existing = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        foreach (self::$data as $k => $v) {
            unset($v['_score']);
            $existing[$k] = $v;
        }
        ksort($existing);
        file_put_contents($file, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }
}
