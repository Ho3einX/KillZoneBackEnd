<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Clock;
use App\Modules\Auth\AdminAuthService;
use App\Modules\Sessions\TokenService;
use App\Support\Uuid;

/** Test data factories (direct inserts; never used in production). */
trait Factory
{
    private static int $seq = 0;

    protected function createUser(array $o = []): array
    {
        self::$seq++;
        $now = Clock::db();
        $n = self::$seq . bin2hex(random_bytes(2));
        $id = $this->db->insert('users', array_merge([
            'public_id' => Uuid::v4(),
            'email' => "player{$n}@gmail.com",
            'codm_uid' => (string) random_int(100000000, 999999999) . self::$seq,
            'codm_username' => "Gamer{$n}",
            'phone' => '0912' . str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT),
            'display_name' => "Player {$n}",
            'avatar' => 'avatar_01',
            'status' => 'active',
            'score' => 0,
            'score_achieved_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $o));
        return $this->db->one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    protected function tokenFor(string $accountType, int $id): string
    {
        return $this->app->get(TokenService::class)->createSession($accountType, $id, ['device_name' => 'Test device'])['access_token'];
    }

    protected function sessionFor(string $accountType, int $id): array
    {
        return $this->app->get(TokenService::class)->createSession($accountType, $id, ['device_name' => 'Test device']);
    }

    protected function userToken(array $user): string
    {
        return $this->tokenFor('user', (int) $user['id']);
    }

    /** Creates an admin whose role holds exactly $permissions. Returns [admin row, access token]. */
    protected function createAdmin(array $permissions = [], array $o = []): array
    {
        self::$seq++;
        $now = Clock::db();
        $roleId = $this->db->insert('roles', ['name' => 'Role ' . self::$seq . bin2hex(random_bytes(2)), 'slug' => 'role-' . self::$seq . bin2hex(random_bytes(2)), 'is_builtin' => 0, 'created_at' => $now, 'updated_at' => $now]);
        foreach ($permissions as $p) {
            $this->db->run('INSERT IGNORE INTO permissions (code, module, owner_only) VALUES (?, ?, 0)', [$p, explode('.', $p)[0]]);
            $this->db->insert('role_permissions', ['role_id' => $roleId, 'permission_code' => $p]);
        }
        $pw = $o['password'] ?? 'AdminPass12345';
        unset($o['password']);
        $id = $this->db->insert('admins', array_merge([
            'public_id' => Uuid::v4(),
            'username' => 'adm_test' . self::$seq . bin2hex(random_bytes(2)),
            'email' => 'admin' . self::$seq . bin2hex(random_bytes(2)) . '@example.com',
            'password_hash' => password_hash($pw, PASSWORD_BCRYPT, ['cost' => 4]),
            'is_owner' => 0,
            'owner_flag' => null,
            'role_id' => $roleId,
            'status' => 'active',
            'must_change_password' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $o));
        $admin = $this->db->one('SELECT * FROM admins WHERE id = ?', [$id]);
        return [$admin, $this->tokenFor('admin', $id)];
    }

    protected function createOwner(): array
    {
        $existing = $this->db->one('SELECT * FROM admins WHERE is_owner = 1');
        if ($existing) {
            return [$existing, $this->tokenFor('admin', (int) $existing['id'])];
        }
        return $this->createAdmin([], ['is_owner' => 1, 'owner_flag' => 1, 'role_id' => null, 'username' => 'owner', 'email' => 'owner@example.com', 'password' => 'OwnerPass12345']);
    }

    protected function staffContext(): \App\Core\AuthContext
    {
        [$owner] = $this->createOwner();
        return new \App\Core\AuthContext('owner', (int) $owner['id'], 'test-session', $owner, [], \App\Core\Clock::db());
    }

    /** Create (and by default publish) a room through the real service. */
    protected function makeRoom(array $o = [], bool $publish = true): array
    {
        $cfg = array_merge([
            'game_type' => 'battle_royale',
            'team_format' => 'solo',
            'player_capacity' => 10,
            'entry_fee' => 0,
            'payout_model' => 'none',
            'start_mode' => 'manual',
            'description' => 'Test room',
        ], $o);
        return $this->app->get(\App\Modules\Rooms\RoomService::class)->create($this->staffContext(), $cfg, $publish);
    }

    protected function roomRow(string $publicId): array
    {
        return $this->db->one('SELECT * FROM rooms WHERE public_id = ?', [$publicId]);
    }

    /** Credit a user's wallet through a real balanced deposit journal. */
    protected function fund(array $user, int $amount): void
    {
        $this->app->get(\App\Modules\Wallet\LedgerService::class)->post('deposit', [
            ['account' => 'user_available', 'account_id' => (int) $user['id'], 'amount' => $amount, 'entry_type' => 'deposit'],
            ['account' => 'external', 'account_id' => 0, 'amount' => -$amount, 'entry_type' => 'deposit'],
        ], ['reference_type' => 'test', 'reference_id' => 0, 'description_key' => 'wallet.desc.deposit']);
    }

    protected function available(array $user): int
    {
        return (int) ($this->db->value('SELECT available FROM wallets WHERE user_id = ?', [$user['id']]) ?? 0);
    }

    protected function reserved(array $user): int
    {
        return (int) ($this->db->value('SELECT reserved FROM wallets WHERE user_id = ?', [$user['id']]) ?? 0);
    }

    protected function assertLedgerConsistent(): void
    {
        $rec = $this->app->get(\App\Modules\Wallet\WalletService::class)->reconcile();
        $this->assertTrue($rec['ok'], 'ledger/wallet reconciliation failed: ' . json_encode($rec));
        $this->assertSame(0, (int) $this->db->value('SELECT COALESCE(SUM(amount),0) FROM ledger_entries'), 'global ledger must sum to zero');
    }

    /** Upload a real (random-pixel) PNG through FileService for the given account. */
    protected function imageFile(string $accountType, int $accountId, string $purpose, array $perms = []): string
    {
        $img = imagecreatetruecolor(8, 8);
        imagefilledrectangle($img, 0, 0, 7, 7, imagecolorallocate($img, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        imagesetpixel($img, random_int(0, 7), random_int(0, 7), imagecolorallocate($img, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        $tmp = tempnam(sys_get_temp_dir(), 'kzimg');
        imagepng($img, $tmp);
        imagedestroy($img);
        $type = $accountType === 'user' ? 'user' : ($accountType === 'owner' ? 'owner' : 'admin');
        $ctx = new \App\Core\AuthContext($type, $accountId, 'test', [], $perms, \App\Core\Clock::db());
        $f = $this->app->get(\App\Modules\Uploads\FileService::class)->upload($ctx, $purpose, ['tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp), 'name' => 'x.png']);
        @unlink($tmp);
        return $f['id'];
    }

    protected function receipt(array $user): string
    {
        return $this->imageFile('user', (int) $user['id'], 'receipt');
    }
}
