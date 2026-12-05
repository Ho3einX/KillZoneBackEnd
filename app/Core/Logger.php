<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Support\RequestId;

/**
 * Structured JSON-lines logger with request correlation IDs and secret redaction.
 * Files: storage/logs/app-YYYY-MM-DD.log (rotated daily, pruned by cron cleanup).
 */
final class Logger
{
    private const REDACT_PATTERN = '/pass(word)?|otp|token|secret|authorization|card|cvv|pan|code_hash|api[_-]?key|private[_-]?key|credential|cookie/i';

    public function __construct(private readonly string $dir, private readonly string $minLevel = 'info')
    {
    }

    public function debug(string $msg, array $ctx = []): void { $this->log('debug', $msg, $ctx); }
    public function info(string $msg, array $ctx = []): void { $this->log('info', $msg, $ctx); }
    public function warning(string $msg, array $ctx = []): void { $this->log('warning', $msg, $ctx); }
    public function error(string $msg, array $ctx = []): void { $this->log('error', $msg, $ctx); }

    public function log(string $level, string $msg, array $ctx = []): void
    {
        $levels = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];
        if (($levels[$level] ?? 1) < ($levels[$this->minLevel] ?? 1)) {
            return;
        }
        $line = json_encode([
            'ts' => Clock::now()->format('Y-m-d\TH:i:s.v\Z'),
            'level' => $level,
            'request_id' => RequestId::current(),
            'message' => $msg,
            'context' => self::redact($ctx),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0750, true);
        }
        @file_put_contents($this->dir . '/app-' . Clock::now()->format('Y-m-d') . '.log', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Recursively redact sensitive keys and long digit sequences (card numbers). */
    public static function redact(mixed $data): mixed
    {
        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                if (is_string($k) && preg_match(self::REDACT_PATTERN, $k)) {
                    $out[$k] = '[REDACTED]';
                } else {
                    $out[$k] = self::redact($v);
                }
            }
            return $out;
        }
        if (is_string($data)) {
            return preg_replace('/\b\d{12,19}\b/', '[REDACTED_NUMBER]', $data);
        }
        return $data;
    }

    /** Delete operational log files older than $days. */
    public function prune(int $days): int
    {
        $n = 0;
        $limit = Clock::now()->modify("-{$days} days")->format('Y-m-d');
        foreach (glob($this->dir . '/app-*.log') ?: [] as $f) {
            if (preg_match('/app-(\d{4}-\d{2}-\d{2})\.log$/', $f, $m) && $m[1] < $limit) {
                @unlink($f);
                $n++;
            }
        }
        return $n;
    }
}
