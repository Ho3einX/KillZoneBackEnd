<?php

// Suggested support ticket categories (Owner-configurable).

use App\Core\Clock;
use App\Core\Database;

return static function (Database $db, bool $demo): void {
    $now = Clock::db();
    $cats = [['financial', 'مالی'], ['tournament', 'مسابقات و تورنمنت'], ['account', 'حساب کاربری'], ['team', 'تیم'], ['technical', 'مشکل فنی'], ['other', 'سایر']];
    foreach ($cats as $i => [$code, $name]) {
        $db->run('INSERT IGNORE INTO ticket_categories (code, name, active, sort_order, created_at, updated_at) VALUES (?, ?, 1, ?, ?, ?)', [$code, $name, $i + 1, $now, $now]);
    }
};
