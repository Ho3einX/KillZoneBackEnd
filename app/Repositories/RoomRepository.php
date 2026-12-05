<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\ApiException;
use App\Core\Database;

final class RoomRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id, bool $forUpdate = false): ?array
    {
        return $this->db->one('SELECT * FROM rooms WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
    }

    public function findByPublicId(string $publicId, bool $forUpdate = false): ?array
    {
        return $this->db->one('SELECT * FROM rooms WHERE public_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$publicId]);
    }

    public function getByPublicId(string $publicId, bool $forUpdate = false): array
    {
        return $this->findByPublicId($publicId, $forUpdate) ?? throw ApiException::notFound('rooms.not_found');
    }

    public function activeRegistration(int $roomId, int $userId): ?array
    {
        return $this->db->one("SELECT * FROM room_registrations WHERE room_id = ? AND user_id = ? AND status = 'registered'", [$roomId, $userId]);
    }

    public function activeRegistrations(int $roomId): array
    {
        return $this->db->all("SELECT * FROM room_registrations WHERE room_id = ? AND status = 'registered' ORDER BY id", [$roomId]);
    }

    public function seatOf(int $roomId, int $userId): ?array
    {
        return $this->db->one('SELECT * FROM room_slots WHERE room_id = ? AND user_id = ?', [$roomId, $userId]);
    }

    public function history(int $roomId, ?string $from, string $to, string $actorType, ?int $actorId, ?string $reason = null): void
    {
        $this->db->insert('room_status_history', [
            'room_id' => $roomId,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'reason' => $reason,
            'created_at' => \App\Core\Clock::db(),
        ]);
    }
}
