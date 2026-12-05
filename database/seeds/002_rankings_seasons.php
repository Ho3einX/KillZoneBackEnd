<?php

// Example rank tiers (NOT fixed business values - the Owner reconfigures them) and the first season.

use App\Core\Clock;
use App\Core\Database;

return static function (Database $db, bool $demo): void {
    $now = Clock::db();
    if (!(int) $db->value('SELECT COUNT(*) FROM rank_tiers')) {
        $tiers = [
            ['جام چوبی', 0, 100], ['برنز', 100, 400], ['نقره', 400, 800], ['طلا', 800, 1400], ['افسانه', 1400, null],
        ];
        foreach ($tiers as $i => [$name, $min, $max]) {
            $db->insert('rank_tiers', ['name' => $name, 'sort_order' => $i + 1, 'min_score' => $min, 'max_score' => $max, 'leaderboard_size' => 30, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
    if (!(int) $db->value('SELECT COUNT(*) FROM seasons')) {
        $db->insert('seasons', [
            'number' => 1,
            'name' => 'فصل ۱',
            'starts_at' => $now,
            'ends_at' => Clock::dbOffset('+30 days'),
            'status' => 'active',
            'active_flag' => 1,
            'created_at' => $now,
        ]);
    }
};
