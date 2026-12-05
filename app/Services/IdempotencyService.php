<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Response;

/**
 * Persists idempotency keys and their results. A replay with the same key and
 * the same payload returns the stored response; a different payload is rejected.
 */
final class IdempotencyService
{
    public function __construct(private readonly Database $db)
    {
    }

    public static function hashPayload(string $endpoint, array $payload): string
    {
        $norm = self::ksortRecursive($payload);
        return hash('sha256', $endpoint . '|' . json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function ksortRecursive(array $a): array
    {
        foreach ($a as &$v) {
            if (is_array($v)) {
                $v = self::ksortRecursive($v);
            }
        }
        unset($v);
        if (!array_is_list($a)) {
            ksort($a);
        }
        return $a;
    }

    /** @param callable():Response $fn */
    public function run(string $scope, string $key, string $endpoint, array $payload, callable $fn): Response
    {
        if ($this->db->inTransaction()) {
            throw new \LogicException('IdempotencyService::run must not be called inside a transaction');
        }
        $hash = self::hashPayload($endpoint, $payload);
        try {
            $this->db->insert('idempotency_keys', [
                'scope' => substr($scope, 0, 64),
                'idem_key' => $key,
                'endpoint' => substr($endpoint, 0, 191),
                'request_hash' => $hash,
                'status' => 'processing',
                'created_at' => Clock::db(),
            ]);
        } catch (\PDOException $e) {
            if (!Database::isDuplicateKey($e)) {
                throw $e;
            }
            $row = $this->db->one('SELECT * FROM idempotency_keys WHERE scope = ? AND idem_key = ?', [substr($scope, 0, 64), $key]);
            if (!$row || !hash_equals($row['request_hash'], $hash) || $row['endpoint'] !== substr($endpoint, 0, 191)) {
                throw new ApiException('errors.idempotency_key_reused', 422, [], [], 'idempotency_key_reused');
            }
            if ($row['status'] === 'processing') {
                throw new ApiException('errors.idempotency_in_progress', 409, [], [], 'idempotency_in_progress');
            }
            $resp = new Response((int) $row['response_status'], json_decode((string) $row['response_body'], true));
            $resp->headers['Idempotent-Replayed'] = 'true';
            return $resp;
        }

        try {
            $response = $fn();
        } catch (ApiException $e) {
            if ($e->status >= 500) {
                $this->forget($scope, $key);
                throw $e;
            }
            $response = Response::error($e);
        } catch (\Throwable $e) {
            $this->forget($scope, $key);
            throw $e;
        }
        if ($response->status >= 500 || $response->filePath !== null) {
            $this->forget($scope, $key);
            return $response;
        }
        $this->db->run(
            'UPDATE idempotency_keys SET status = ?, response_status = ?, response_body = ?, completed_at = ? WHERE scope = ? AND idem_key = ?',
            ['completed', $response->status, json_encode($response->payload, JSON_UNESCAPED_UNICODE), Clock::db(), substr($scope, 0, 64), $key]
        );
        return $response;
    }

    private function forget(string $scope, string $key): void
    {
        $this->db->run('DELETE FROM idempotency_keys WHERE scope = ? AND idem_key = ?', [substr($scope, 0, 64), $key]);
    }

    public function prune(int $days): int
    {
        return $this->db->run('DELETE FROM idempotency_keys WHERE created_at < ?', [Clock::dbOffset("-{$days} days")])->rowCount();
    }
}
