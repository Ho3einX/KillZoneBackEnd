<?php

declare(strict_types=1);

namespace App\Modules\Teams;

use App\Core\Database;

/**
 * Answers whether a team / a member currently has active room participation
 * "with their team" (registered via that team in a room that has not ended).
 * Active = room status open, full, locked or live.
 */
final class TeamParticipation
{
    public function __construct(private readonly Database $db)
    {
    }

    private function roomsReady(): bool
    {
        static $ready = null;
        return $ready ??= (bool) $this->db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'room_registrations'");
    }

    public function teamHasActive(int $teamId): bool
    {
        if (!$this->roomsReady()) {
            return false;
        }
        return (bool) $this->db->value(
            "SELECT 1 FROM room_registrations rr JOIN rooms r ON r.id = rr.room_id
             WHERE rr.team_id = ? AND rr.status = 'registered' AND r.status IN ('open','full','locked','live') LIMIT 1",
            [$teamId]
        );
    }

    public function memberHasActive(int $teamId, int $userId): bool
    {
        if (!$this->roomsReady()) {
            return false;
        }
        return (bool) $this->db->value(
            "SELECT 1 FROM room_registrations rr JOIN rooms r ON r.id = rr.room_id
             WHERE rr.team_id = ? AND rr.user_id = ? AND rr.status = 'registered' AND r.status IN ('open','full','locked','live') LIMIT 1",
            [$teamId, $userId]
        );
    }
}
