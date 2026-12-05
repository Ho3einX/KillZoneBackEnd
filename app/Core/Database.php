<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Thin PDO wrapper: prepared statements only, UTC session, utf8mb4,
 * nested transactions via savepoints and deadlock retry at the outermost level.
 */
final class Database
{
    private ?PDO $pdo = null;
    private int $depth = 0;

    public function __construct(private readonly array $cfg)
    {
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $c = $this->cfg;
            $dsn = $c['dsn'] ?? sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $c['host'] ?? '127.0.0.1',
                (int) ($c['port'] ?? 3306),
                $c['database'] ?? ''
            );
            if (!empty($c['socket'])) {
                $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $c['socket'], $c['database'] ?? '');
            }
            $this->pdo = new PDO($dsn, $c['username'] ?? '', $c['password'] ?? '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            $this->pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            $this->pdo->exec("SET time_zone = '+00:00'");
            $this->pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            $this->pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");
        }
        return $this->pdo;
    }

    public function disconnect(): void
    {
        $this->pdo = null;
        $this->depth = 0;
    }

    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        foreach (array_values(array_is_list($params) ? $params : []) as $i => $v) {
            $stmt->bindValue($i + 1, $v, $this->type($v));
        }
        if (!array_is_list($params)) {
            foreach ($params as $k => $v) {
                $stmt->bindValue(is_int($k) ? $k + 1 : ':' . ltrim((string) $k, ':'), $v, $this->type($v));
            }
        }
        $stmt->execute();
        return $stmt;
    }

    private function type(mixed $v): int
    {
        return match (true) {
            is_int($v) => PDO::PARAM_INT,
            is_bool($v) => PDO::PARAM_BOOL,
            $v === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
    }

    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function column(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Insert a row; column names are validated identifiers (never user input). */
    public function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        foreach ($cols as $c) {
            $this->assertIdentifier($c);
        }
        $this->assertIdentifier($table);
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            implode(',', array_map(fn ($c) => "`$c`", $cols)),
            implode(',', array_fill(0, count($cols), '?'))
        );
        $this->run($sql, array_values($data));
        return (int) $this->pdo()->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $this->assertIdentifier($table);
        $sets = [];
        foreach (array_keys($data) as $c) {
            $this->assertIdentifier($c);
            $sets[] = "`$c` = ?";
        }
        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(', ', $sets), $where);
        return $this->run($sql, array_merge(array_values($data), $whereParams))->rowCount();
    }

    private function assertIdentifier(string $name): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException('Invalid SQL identifier');
        }
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Run $fn inside a transaction. Nested calls use savepoints. The outermost
     * level retries on deadlock / lock-wait timeout.
     * @template T
     * @param callable(self):T $fn
     * @return T
     */
    public function transaction(callable $fn, int $retries = 3): mixed
    {
        if ($this->depth > 0) {
            $sp = 'sp' . $this->depth;
            $this->pdo()->exec("SAVEPOINT $sp");
            $this->depth++;
            try {
                $result = $fn($this);
                $this->depth--;
                $this->pdo()->exec("RELEASE SAVEPOINT $sp");
                return $result;
            } catch (\Throwable $e) {
                $this->depth--;
                try {
                    $this->pdo()->exec("ROLLBACK TO SAVEPOINT $sp");
                } catch (\Throwable) {
                }
                throw $e;
            }
        }

        $attempt = 0;
        while (true) {
            $attempt++;
            $this->pdo()->beginTransaction();
            $this->depth = 1;
            try {
                $result = $fn($this);
                $this->pdo()->commit();
                $this->depth = 0;
                return $result;
            } catch (\Throwable $e) {
                $this->depth = 0;
                if ($this->pdo()->inTransaction()) {
                    $this->pdo()->rollBack();
                }
                if ($e instanceof PDOException && $this->isRetryable($e) && $attempt < $retries) {
                    usleep(random_int(5000, 40000) * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    private function isRetryable(PDOException $e): bool
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        return in_array($code, [1213, 1205], true);
    }

    public static function isDuplicateKey(\Throwable $e): bool
    {
        return $e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
