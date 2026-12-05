<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

final class UserRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id, bool $forUpdate = false): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
    }

    public function findByPublicId(string $publicId): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE public_id = ?', [$publicId]);
    }

    public function findByEmail(string $email): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE email = ?', [$email]);
    }

    public function codmUidTaken(string $uid, ?int $exceptId = null): bool
    {
        return (bool) $this->db->value('SELECT 1 FROM users WHERE codm_uid = ? AND id <> ?', [$uid, $exceptId ?? 0]);
    }

    public function create(array $data): int
    {
        return $this->db->insert('users', $data);
    }

    public function update(int $id, array $data): void
    {
        $this->db->update('users', $data, 'id = ?', [$id]);
    }

    /** @return array<int, array> keyed by id */
    public function findMany(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $rows = $this->db->all('SELECT * FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }
}
