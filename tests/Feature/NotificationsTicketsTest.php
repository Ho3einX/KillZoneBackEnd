<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Notifications\NotificationService;
use App\Modules\Notifications\PushService;
use App\Services\Http\HttpClient;
use Tests\Factory;
use Tests\TestCase;

final class FakeHttp extends HttpClient
{
    public array $calls = [];
    public int $fcmStatus = 200;

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 10): array
    {
        $this->calls[] = compact('method', 'url', 'body');
        if (str_contains($url, 'oauth2.googleapis.com')) {
            return ['status' => 200, 'body' => json_encode(['access_token' => 'fake-token', 'expires_in' => 3600])];
        }
        return ['status' => $this->fcmStatus, 'body' => '{}'];
    }
}

final class NotificationsTicketsTest extends TestCase
{
    use Factory;

    public function testNotificationListUnreadReadAllAndIdor(): void
    {
        $u = $this->createUser();
        $other = $this->createUser();
        $svc = $this->app->get(NotificationService::class);
        $id1 = $svc->notifyUser((int) $u['id'], 'deposit_approved', ['amount' => '10,000'], 'wallet', null);
        $svc->notifyUser((int) $u['id'], 'ticket_reply', ['title' => 'x'], 'ticket', 'abc');
        $foreign = $svc->notifyUser((int) $other['id'], 'deposit_approved', ['amount' => '1'], 'wallet', null);
        $t = $this->userToken($u);
        $list = $this->json($this->call('GET', '/api/v1/notifications?per_page=1', [], $t))['data'];
        $this->assertSame(2, $list['pagination']['total']);
        $this->assertCount(1, $list['items']);
        $this->assertSame(2, $list['unread_count']);
        $this->assertPersian($list['items'][0]['title']);
        $this->assertSame(['type' => 'ticket', 'id' => 'abc'], $list['items'][0]['deep_link']);
        $this->assertStatus(404, $this->call('POST', "/api/v1/notifications/$foreign/read", [], $t));
        $this->assertSame(1, $this->json($this->call('POST', "/api/v1/notifications/$id1/read", [], $t))['data']['unread_count']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/notifications/read-all', [], $t));
        $this->assertSame(0, $this->json($this->call('GET', '/api/v1/notifications/unread-count', [], $t))['data']['unread_count']);
        $this->assertStatus(422, $this->call('GET', '/api/v1/notifications?per_page=1000', [], $t), 'page size bounded');
    }

    private function firebaseFile(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $path = sys_get_temp_dir() . '/kz-test/private/firebase-' . bin2hex(random_bytes(4)) . '.json';
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, json_encode(['client_email' => 'svc@test.iam.gserviceaccount.com', 'private_key' => $pem]));
        return $path;
    }

    public function testPushOutboxDeliveryRetryAndInAppNeverLost(): void
    {
        $fake = new FakeHttp();
        $this->app->container->set(HttpClient::class, $fake);
        $this->setting('modules', ['push' => true]);
        $this->setting('firebase', ['project_id' => 'kz-test', 'credentials_path' => $this->firebaseFile()]);
        @unlink(sys_get_temp_dir() . '/kz-test/private/fcm_token.json');
        $u = $this->createUser();
        $s = $this->sessionFor('user', (int) $u['id']);
        $this->call('PUT', '/api/v1/sessions/current/push-token', ['push_token' => 'device-token-1'], $s['access_token']);
        $svc = $this->app->get(NotificationService::class);
        $svc->notifyUser((int) $u['id'], 'room_started', ['room' => 'Battle Royale | 42'], 'room', 'r1');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM push_outbox WHERE status = 'pending'"));
        $stats = $this->app->get(PushService::class)->processOutbox();
        $this->assertSame(1, $stats['sent']);
        $fcm = array_values(array_filter($fake->calls, fn ($c) => str_contains($c['url'], 'fcm.googleapis.com')));
        $this->assertStringContainsString('device-token-1', $fcm[0]['body']);
        // failure -> retry with backoff, in-app notification still there
        $fake->fcmStatus = 500;
        $svc->notifyUser((int) $u['id'], 'room_started', ['room' => 'x'], 'room', 'r2');
        $stats = $this->app->get(PushService::class)->processOutbox();
        $this->assertSame(1, $stats['retry']);
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM notifications WHERE recipient_id = ?', [$u['id']]));
        $this->assertSame('fcm_http_500', $this->db->value("SELECT last_error FROM push_outbox WHERE status = 'pending'"));
    }

    public function testInvalidFirebaseConfigPersianErrorAndAuditButInAppWorks(): void
    {
        $this->setting('modules', ['push' => true]);
        $this->setting('firebase', ['project_id' => 'kz', 'credentials_path' => '/nonexistent/firebase.json']);
        [, $owner] = $this->createOwner();
        $r = $this->call('POST', '/api/v1/owner/push/test', [], $owner);
        $this->assertStatus(422, $r);
        $this->assertPersian($this->json($r)['message']);
        $this->assertStringNotContainsString('/nonexistent', json_encode($this->json($r)));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'push.config_invalid'"));
        $u = $this->createUser();
        $this->app->get(NotificationService::class)->notifyUser((int) $u['id'], 'room_started', ['room' => 'x']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM notifications'));
        $this->setting('modules', ['push' => false]);
        $this->assertSame(1, $this->app->get(PushService::class)->processOutbox()['skipped']);
    }

    public function testAnnouncementFanOutAndAudience(): void
    {
        [, $mgr] = $this->createAdmin(['announcements.manage']);
        $low = $this->createUser(['score' => 10]);
        $high = $this->createUser(['score' => 500]);
        $silverTier = (int) $this->db->value('SELECT id FROM rank_tiers WHERE min_score = 400');
        $r = $this->call('POST', '/api/v1/admin/announcements', ['title' => 'تورنمنت جدید', 'body' => 'ثبت‌نام آغاز شد', 'audience' => 'rank_tier', 'audience_value' => (string) $silverTier, 'notify' => true], $mgr);
        $this->assertStatus(201, $r);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE type = 'announcement' AND recipient_id = ?", [$high['id']]));
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE type = 'announcement' AND recipient_id = ?", [$low['id']]));
        $this->assertCount(1, $this->json($this->call('GET', '/api/v1/announcements', [], $this->userToken($high)))['data']['items']);
        $this->assertCount(0, $this->json($this->call('GET', '/api/v1/announcements', [], $this->userToken($low)))['data']['items']);
    }

    public function testTicketLifecycleOneActiveNoReopen(): void
    {
        $u = $this->createUser();
        $t = $this->userToken($u);
        $cat = (int) $this->db->value("SELECT id FROM ticket_categories WHERE code = 'financial'");
        $r = $this->call('POST', '/api/v1/tickets', ['category_id' => $cat, 'title' => 'مشکل واریز', 'body' => 'واریز من تأیید نشده'], $t);
        $this->assertStatus(201, $r);
        $tid = $this->json($r)['data']['id'];
        $this->assertSame('pending', $this->json($r)['data']['status']);
        $second = $this->call('POST', '/api/v1/tickets', ['category_id' => $cat, 'title' => 'دوم', 'body' => 'x'], $t);
        $this->assertStatus(409, $second);
        $this->assertPersian($this->json($second)['message']);
        [, $support] = $this->createAdmin(['tickets.view', 'tickets.reply', 'tickets.close']);
        [, $viewer] = $this->createAdmin(['tickets.view']);
        $this->assertStatus(403, $this->call('POST', "/api/v1/admin/tickets/$tid/messages", ['body' => 'hi'], $viewer));
        $this->assertStatus(200, $this->call('POST', "/api/v1/admin/tickets/$tid/accept", [], $support));
        $this->assertStatus(200, $this->call('POST', "/api/v1/admin/tickets/$tid/messages", ['body' => 'در حال بررسی'], $support));
        $this->assertStatus(200, $this->call('POST', "/api/v1/tickets/$tid/messages", ['body' => 'ممنون'], $t));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE type = 'ticket_reply'"));
        $this->assertStatus(200, $this->call('POST', "/api/v1/tickets/$tid/close", [], $t));
        // closed tickets cannot be reopened or messaged
        $this->assertStatus(409, $this->call('POST', "/api/v1/tickets/$tid/messages", ['body' => 'again'], $t));
        $this->assertStatus(409, $this->call('POST', "/api/v1/admin/tickets/$tid/accept", [], $support));
        // a new ticket is allowed after closing
        $n = $this->call('POST', '/api/v1/tickets', ['category_id' => $cat, 'title' => 'جدید', 'body' => 'x'], $t);
        $this->assertStatus(201, $n);
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/tickets/' . $this->json($n)['data']['id'] . '/cancel', [], $support));
        // history preserved
        $full = $this->json($this->call('GET', "/api/v1/admin/tickets/$tid", [], $support))['data'];
        $this->assertCount(3, $full['messages']);
        $this->assertSame(['pending', 'open', 'closed'], array_column($full['status_history'], 'to'));
        // other users cannot read the ticket
        $this->assertStatus(404, $this->call('GET', "/api/v1/tickets/$tid", [], $this->userToken($this->createUser())));
    }
}
