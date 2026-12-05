<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\ApiException;
use App\Core\Response;
use App\Services\IdempotencyService;
use App\Services\RateLimiter;
use Tests\TestCase;

final class KernelTest extends TestCase
{
    public function testHealthEnvelope(): void
    {
        $r = $this->call('GET', '/api/v1/system/health');
        $this->assertStatus(200, $r);
        $j = $this->json($r);
        $this->assertTrue($j['success']);
        $this->assertPersian($j['message']);
        $this->assertArrayHasKey('request_id', $j);
        $this->assertSame('nosniff', $r->headers['X-Content-Type-Options']);
    }

    public function testUnknownRouteIsPersian404WithoutInternals(): void
    {
        $r = $this->call('GET', '/api/v1/nope');
        $this->assertStatus(404, $r);
        $j = $this->json($r);
        $this->assertFalse($j['success']);
        $this->assertPersian($j['message']);
    }

    public function testInvalidJsonRejected(): void
    {
        $req = new \App\Core\Request('POST', '/api/v1/system/health', [], [], ['content-type' => 'application/json'], [], ['REMOTE_ADDR' => '1.1.1.1'], '{bad', true);
        $r = $this->app->handle($req);
        $this->assertStatus(400, $r);
    }

    public function testCorsAllowlist(): void
    {
        $ok = $this->call('GET', '/api/v1/system/health', [], null, ['Origin' => 'https://admin.example.test']);
        $this->assertSame('https://admin.example.test', $ok->headers['Access-Control-Allow-Origin'] ?? null);
        $bad = $this->call('GET', '/api/v1/system/health', [], null, ['Origin' => 'https://evil.example']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $bad->headers);
    }

    public function testRateLimiterWindow(): void
    {
        $rl = $this->app->get(RateLimiter::class);
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($rl->hit('t:x', 3, 60)['allowed']);
        }
        $res = $rl->hit('t:x', 3, 60);
        $this->assertFalse($res['allowed']);
        $this->assertGreaterThan(0, $res['retry_after']);
        \App\Core\Clock::freeze(\App\Core\Clock::now()->modify('+61 seconds'));
        $this->assertTrue($rl->hit('t:x', 3, 60)['allowed']);
    }

    public function testIdempotencyReplayAndPayloadMismatch(): void
    {
        $svc = $this->app->get(IdempotencyService::class);
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return Response::ok('common.ok', ['n' => $calls]);
        };
        $a = $svc->run('user:1', 'key-12345678', 'POST /x', ['a' => 1], $fn);
        $b = $svc->run('user:1', 'key-12345678', 'POST /x', ['a' => 1], $fn);
        $this->assertSame(1, $calls);
        $this->assertSame($a->payload['data'], $b->payload['data']);
        $this->expectException(ApiException::class);
        $svc->run('user:1', 'key-12345678', 'POST /x', ['a' => 2], $fn);
    }
}
