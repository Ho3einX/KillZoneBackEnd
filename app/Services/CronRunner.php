<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Container;
use App\Core\Logger;

/**
 * Shared-hosting cron task runner. Each task runs under a database lease lock
 * so overlapping cron invocations (or an HTTP trigger) never execute it twice
 * concurrently. All tasks are idempotent.
 */
final class CronRunner
{
    /** task => [class, method, lock ttl seconds] */
    public const TASKS = [
        'rooms' => [\App\Modules\Rooms\RoomService::class, 'runScheduled', 240],
        'restrictions' => [\App\Modules\Users\RestrictionService::class, 'expireDue', 120],
        'suspensions' => [\App\Modules\Users\UserService::class, 'expireSuspensions', 120],
        'seasons' => [\App\Modules\Seasons\SeasonService::class, 'runScheduled', 600],
        'push' => [\App\Modules\Notifications\PushService::class, 'processOutbox', 240],
        'cleanup' => [self::class, 'cleanup', 600],
    ];

    public function __construct(private readonly Container $c, private readonly CronLock $locks, private readonly Logger $logger)
    {
    }

    public function available(): array
    {
        return array_keys(array_filter(self::TASKS, fn ($t) => class_exists($t[0])));
    }

    /** @return array<string, mixed> results per task */
    public function run(array $tasks): array
    {
        $out = [];
        foreach ($tasks as $task) {
            if (!isset(self::TASKS[$task]) || !class_exists(self::TASKS[$task][0])) {
                $out[$task] = 'unknown';
                continue;
            }
            [$class, $method, $ttl] = self::TASKS[$task];
            $token = $this->locks->acquire('cron:' . $task, $ttl);
            if ($token === null) {
                $out[$task] = 'locked';
                continue;
            }
            try {
                $out[$task] = $class === self::class ? $this->cleanup() : $this->c->get($class)->$method();
            } catch (\Throwable $e) {
                $this->logger->error('cron_task_failed', ['task' => $task, 'exception' => get_class($e), 'message' => $e->getMessage()]);
                $out[$task] = 'failed';
            } finally {
                $this->locks->release('cron:' . $task, $token);
            }
        }
        return $out;
    }

    /** Bounded retention for operational data (never financial/audit records). */
    public function cleanup(): array
    {
        $s = $this->c->get(SettingsService::class);
        $db = $this->c->get(\App\Core\Database::class);
        return [
            'logs' => $this->logger->prune($s->int('retention.operational_log_days') ?: 30),
            'rate_limits' => $this->c->get(RateLimiter::class)->prune(),
            'idempotency' => $this->c->get(IdempotencyService::class)->prune($s->int('retention.idempotency_days') ?: 30),
            'otp' => $db->run('DELETE FROM otp_codes WHERE created_at < ?', [\App\Core\Clock::dbOffset('-7 days')])->rowCount(),
            'registration_tokens' => $db->run('DELETE FROM registration_tokens WHERE expires_at < ?', [\App\Core\Clock::dbOffset('-1 day')])->rowCount(),
        ];
    }
}
