<?php

declare(strict_types=1);

namespace App\Modules\Home;

use App\Core\Clock;
use App\Core\Database;
use App\Modules\Announcements\AnnouncementService;
use App\Modules\Banners\BannerService;
use App\Modules\Deposits\DepositService;
use App\Modules\Notifications\NotificationService;
use App\Modules\Rankings\RankService;
use App\Modules\Rooms\RoomPresenter;
use App\Modules\Rooms\RoomService;
use App\Modules\Wallet\WalletService;
use App\Repositories\UserRepository;
use App\Services\SettingsService;

/** Compact home dashboard; every list is capped and also available through its own paginated endpoint. */
final class HomeService
{
    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly RankService $ranks,
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly BannerService $banners,
        private readonly DepositService $deposits,
        private readonly RoomService $rooms,
        private readonly AnnouncementService $announcements,
        private readonly SettingsService $settings,
    ) {
    }

    public function availableRoomsGrouped(int $perGroup = 5): array
    {
        $out = [];
        foreach (['battle_royale', 'multiplayer'] as $gt) {
            foreach (['solo', 'duo', 'squad'] as $tf) {
                $rows = $this->db->all(
                    "SELECT * FROM rooms WHERE status = 'open' AND game_type = ? AND team_format = ? ORDER BY start_at IS NULL, start_at ASC, id DESC LIMIT " . max(1, min(20, $perGroup)),
                    [$gt, $tf]
                );
                $out[$gt][$tf] = array_map(fn ($r) => RoomPresenter::present($r), $rows);
            }
        }
        return $out;
    }

    public function dashboard(int $userId): array
    {
        $u = $this->users->find($userId);
        $rank = $this->ranks->myRank($u);
        $mods = $this->settings->group('modules');
        return [
            'profile' => [
                'id' => $u['public_id'],
                'display_name' => $u['display_name'],
                'avatar' => $u['avatar'],
                'avatar_frame' => \App\Modules\Users\AvatarFrames::forRow($u),
                'score' => (int) $u['score'],
                'rank' => $rank['tier'],
                'position_in_rank' => $rank['position_in_tier'],
            ],
            'wallet' => $this->wallets->balance($userId),
            'notifications' => ['unread_count' => $this->notifications->unreadCount('user', $userId), 'poll_after_seconds' => 30],
            'banners' => $mods['banners'] ? $this->banners->active(10) : [],
            'announcements' => $mods['announcements'] ? $this->announcements->forUser($u, 3) : [],
            'top_players' => $mods['rankings'] ? $this->ranks->topPlayers(max(1, $this->settings->int('rankings.top_players_on_home'))) : [],
            'latest_deposits' => $this->deposits->latestPublic(10),
            'my_active_rooms' => array_slice($this->rooms->myActiveRooms($userId), 0, 5),
            'available_rooms' => $mods['rooms'] ? $this->availableRoomsGrouped(5) : [],
            'server_time' => Clock::now()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** Owner dashboard summary. */
    public function ownerSummary(): array
    {
        $count = fn (string $sql, array $p = []) => (int) $this->db->value($sql, $p);
        $byStatus = fn (string $table) => array_column($this->db->all("SELECT status, COUNT(*) c FROM $table GROUP BY status"), 'c', 'status');
        $report = $this->wallets->report(null, null);
        return [
            'users' => [
                'total' => $count('SELECT COUNT(*) FROM users'),
                'by_status' => array_map('intval', $byStatus('users')),
                'new_last_7_days' => $count('SELECT COUNT(*) FROM users WHERE created_at > ?', [Clock::dbOffset('-7 days')]),
            ],
            'rooms' => ['by_status' => array_map('intval', $byStatus('rooms'))],
            'wallet_liabilities' => $report['wallet_liabilities'],
            'deposits' => [
                'pending_count' => $count("SELECT COUNT(*) FROM deposits WHERE status = 'pending'"),
                'pending_amount' => $count("SELECT COALESCE(SUM(amount),0) FROM deposits WHERE status = 'pending'"),
                'approved_last_30_days' => $count("SELECT COALESCE(SUM(amount),0) FROM deposits WHERE status = 'approved' AND reviewed_at > ?", [Clock::dbOffset('-30 days')]),
            ],
            'withdrawals' => [
                'open_count' => $count("SELECT COUNT(*) FROM withdrawals WHERE status IN ('pending','approved','processing')"),
                'open_amount' => $count("SELECT COALESCE(SUM(amount),0) FROM withdrawals WHERE status IN ('pending','approved','processing')"),
            ],
            'tickets' => ['pending' => $count("SELECT COUNT(*) FROM tickets WHERE status = 'pending'"), 'open' => $count("SELECT COUNT(*) FROM tickets WHERE status = 'open'")],
            'security' => [
                'events_last_24h' => array_map('intval', array_column($this->db->all('SELECT severity, COUNT(*) c FROM security_events WHERE created_at > ? GROUP BY severity', [Clock::dbOffset('-24 hours')]), 'c', 'severity')),
                'active_ip_blocks' => $count('SELECT COUNT(*) FROM ip_blocks WHERE unblocked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)', [Clock::db()]),
                'recent_critical' => array_map(fn ($e) => ['type' => $e['type'], 'ip' => $e['ip'], 'at' => Clock::iso($e['created_at'])],
                    $this->db->all("SELECT * FROM security_events WHERE severity = 'critical' ORDER BY id DESC LIMIT 5")),
            ],
            'platform_revenue' => $report['platform_revenue'],
            'generated_at' => Clock::now()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
