<?php

declare(strict_types=1);

// Public-profile sections contributed by rankings/badges/matches; each is gated by a privacy flag.

use App\Core\Container;
use App\Modules\Rankings\RankService;
use App\Modules\Rewards\BadgeService;
use App\Modules\Users\PublicProfileService;

return static function (): void {
    PublicProfileService::registerSection('rank', 'show_rank', static function (Container $c, array $u) {
        return RankService::presentTier($c->get(RankService::class)->tierFor((int) $u['score']));
    });
    PublicProfileService::registerSection('badges', 'show_badges', static function (Container $c, array $u) {
        return $c->get(BadgeService::class)->activeFor((int) $u['id']);
    });
    PublicProfileService::registerSection('matches', 'show_matches', static function (Container $c, array $u) {
        $db = $c->get(\App\Core\Database::class);
        $played = (int) $db->value(
            "SELECT COUNT(*) FROM room_registrations rr JOIN rooms r ON r.id = rr.room_id WHERE rr.user_id = ? AND rr.status = 'registered' AND r.status = 'completed'",
            [$u['id']]
        );
        $recent = $db->all(
            "SELECT r.public_id, r.game_type, r.display_code, r.completed_at FROM room_registrations rr JOIN rooms r ON r.id = rr.room_id
             WHERE rr.user_id = ? AND rr.status = 'registered' AND r.status = 'completed' ORDER BY r.completed_at DESC LIMIT 5",
            [$u['id']]
        );
        return [
            'completed_matches' => $played,
            'recent' => array_map(fn ($r) => [
                'room_id' => $r['public_id'],
                'display_name' => \App\Modules\Rooms\RoomPresenter::displayName($r),
                'completed_at' => \App\Core\Clock::iso($r['completed_at']),
            ], $recent),
        ];
    });
};
