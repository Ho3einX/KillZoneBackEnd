<?php

declare(strict_types=1);

namespace App\Modules\Tickets;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Container;
use App\Core\Database;
use App\Core\Lang;
use App\Modules\Notifications\NotificationService;
use App\Modules\Users\RestrictionService;
use App\Services\AuditService;
use App\Support\Paginator;
use App\Support\Uuid;

/**
 * Support tickets: pending (awaiting support acceptance) -> open -> closed, or
 * cancelled from pending/open. Closed tickets are never reopened. A user can
 * hold only ONE unresolved (pending/open) ticket: enforced by
 * UNIQUE(user_id, active_flag) inside a transaction, so concurrent creations
 * cannot both succeed. Messages/attachments/history are never deleted.
 */
final class TicketService
{
    public function __construct(
        private readonly Database $db,
        private readonly RestrictionService $restrictions,
        private readonly NotificationService $notifications,
        private readonly AuditService $audit,
        private readonly Container $container,
    ) {
    }

    public function categories(bool $all = false): array
    {
        return array_map(fn ($c) => ['id' => (int) $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'active' => (bool) $c['active'], 'sort_order' => (int) $c['sort_order']],
            $this->db->all('SELECT * FROM ticket_categories' . ($all ? '' : ' WHERE active = 1') . ' ORDER BY sort_order, id'));
    }

    public function saveCategory(?int $id, array $v): array
    {
        $now = Clock::db();
        if ($id === null) {
            try {
                $id = $this->db->insert('ticket_categories', ['code' => $v['code'], 'name' => $v['name'], 'active' => (int) ($v['active'] ?? true), 'sort_order' => $v['sort_order'] ?? 0, 'created_at' => $now, 'updated_at' => $now]);
            } catch (\PDOException $e) {
                if (Database::isDuplicateKey($e)) {
                    throw new \App\Core\ValidationException(['code' => [__('validation.unique', ['field' => Lang::field('code')])]]);
                }
                throw $e;
            }
        } else {
            if (!$this->db->value('SELECT 1 FROM ticket_categories WHERE id = ?', [$id])) {
                throw ApiException::notFound();
            }
            $upd = array_intersect_key($v, ['name' => 1, 'active' => 1, 'sort_order' => 1]);
            if (isset($upd['active'])) {
                $upd['active'] = $upd['active'] ? 1 : 0;
            }
            $upd['updated_at'] = $now;
            $this->db->update('ticket_categories', $upd, 'id = ?', [$id]);
        }
        $this->audit->log('owner.ticket_category_saved', 'ticket_category', $id, null, $v);
        return array_values(array_filter($this->categories(true), fn ($c) => $c['id'] === $id))[0];
    }

    /** Validate attachment file ids (owned images uploaded for tickets). */
    private function attachments(array $fileIds, string $ownerType, int $ownerId): array
    {
        $fileIds = array_values(array_unique(array_map('strval', $fileIds)));
        if (count($fileIds) > 5) {
            throw \App\Core\ValidationException::field('attachments', 'validation.max', ['max' => 5]);
        }
        if ($fileIds && class_exists(\App\Modules\Uploads\FileService::class)) {
            $files = $this->container->get(\App\Modules\Uploads\FileService::class);
            foreach ($fileIds as $f) {
                try {
                    $files->assertOwnedFile($f, $ownerType, $ownerId, 'ticket');
                } catch (ApiException) {
                    throw new \App\Core\ValidationException(['attachments' => [__('tickets.attachment_invalid')]]);
                }
            }
        }
        return $fileIds;
    }

    private function addMessage(int $ticketId, string $authorType, ?int $authorId, string $body, array $fileIds): int
    {
        $mid = $this->db->insert('ticket_messages', ['ticket_id' => $ticketId, 'author_type' => $authorType, 'author_id' => $authorId, 'body' => $body, 'created_at' => Clock::db()]);
        foreach ($fileIds as $f) {
            $this->db->insert('ticket_attachments', ['message_id' => $mid, 'file_id' => $f, 'created_at' => Clock::db()]);
        }
        $this->db->update('tickets', ['updated_at' => Clock::db()], 'id = ?', [$ticketId]);
        return $mid;
    }

    private function history(int $ticketId, ?string $from, string $to, string $actorType, ?int $actorId): void
    {
        $this->db->insert('ticket_status_history', ['ticket_id' => $ticketId, 'from_status' => $from, 'to_status' => $to, 'actor_type' => $actorType, 'actor_id' => $actorId, 'created_at' => Clock::db()]);
    }

    public function create(int $userId, int $categoryId, string $title, string $body, array $attachments): array
    {
        $this->restrictions->assertAllowed($userId, 'create_tickets');
        if (!$this->db->value('SELECT 1 FROM ticket_categories WHERE id = ? AND active = 1', [$categoryId])) {
            throw new \App\Core\ValidationException(['category_id' => [__('tickets.category_invalid')]]);
        }
        $files = $this->attachments($attachments, 'user', $userId);
        $id = $this->db->transaction(function () use ($userId, $categoryId, $title, $body, $files) {
            $this->db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($this->db->value("SELECT 1 FROM tickets WHERE user_id = ? AND status IN ('pending','open')", [$userId])) {
                throw new ApiException('tickets.active_exists', 409, [], [], 'active_ticket_exists');
            }
            try {
                $id = $this->db->insert('tickets', [
                    'public_id' => Uuid::v4(), 'user_id' => $userId, 'category_id' => $categoryId, 'title' => $title,
                    'status' => 'pending', 'active_flag' => 1, 'created_at' => Clock::db(), 'updated_at' => Clock::db(),
                ]);
            } catch (\PDOException $e) {
                if (Database::isDuplicateKey($e)) {
                    throw new ApiException('tickets.active_exists', 409, [], [], 'active_ticket_exists');
                }
                throw $e;
            }
            $this->addMessage($id, 'user', $userId, $body, $files);
            $this->history($id, null, 'pending', 'user', $userId);
            $this->audit->log('tickets.created', 'ticket', $id, null, ['category_id' => $categoryId], [], 'user', $userId);
            return $id;
        });
        return $this->present($this->db->one('SELECT * FROM tickets WHERE id = ?', [$id]), true);
    }

    public function present(array $t, bool $withMessages, bool $staff = false): array
    {
        $cat = $this->db->one('SELECT code, name FROM ticket_categories WHERE id = ?', [$t['category_id']]);
        $out = [
            'id' => $t['public_id'],
            'title' => $t['title'],
            'category' => ['id' => (int) $t['category_id'], 'code' => $cat['code'] ?? null, 'name' => $cat['name'] ?? null],
            'status' => $t['status'],
            'status_label' => Lang::label('ticket_status', $t['status']),
            'created_at' => Clock::iso($t['created_at']),
            'updated_at' => Clock::iso($t['updated_at']),
            'closed_at' => Clock::iso($t['closed_at']),
        ];
        if ($staff) {
            $u = $this->db->one('SELECT public_id, display_name FROM users WHERE id = ?', [$t['user_id']]);
            $out['user'] = ['id' => $u['public_id'], 'display_name' => $u['display_name']];
            $out['assigned_admin_id'] = $t['assigned_admin_id'] !== null ? (int) $t['assigned_admin_id'] : null;
        }
        if ($withMessages) {
            $msgs = $this->db->all('SELECT * FROM ticket_messages WHERE ticket_id = ? ORDER BY id', [$t['id']]);
            $att = [];
            if ($msgs) {
                foreach ($this->db->all('SELECT * FROM ticket_attachments WHERE message_id IN (' . implode(',', array_map(fn ($m) => (int) $m['id'], $msgs)) . ')') as $a) {
                    $att[(int) $a['message_id']][] = $a['file_id'];
                }
            }
            $out['messages'] = array_map(fn ($m) => [
                'id' => (int) $m['id'],
                'author' => $m['author_type'] === 'user' ? 'user' : 'support',
                'author_id' => $staff ? ($m['author_id'] !== null ? (int) $m['author_id'] : null) : null,
                'body' => $m['body'],
                'attachments' => $att[(int) $m['id']] ?? [],
                'created_at' => Clock::iso($m['created_at']),
            ], $msgs);
            if ($staff) {
                $out['status_history'] = array_map(fn ($h) => ['from' => $h['from_status'], 'to' => $h['to_status'], 'actor_type' => $h['actor_type'], 'actor_id' => $h['actor_id'] !== null ? (int) $h['actor_id'] : null, 'at' => Clock::iso($h['created_at'])],
                    $this->db->all('SELECT * FROM ticket_status_history WHERE ticket_id = ? ORDER BY id', [$t['id']]));
            }
        }
        return $out;
    }

    public function mine(int $userId, int $page, int $perPage): array
    {
        return Paginator::paginate($this->db, 'SELECT * FROM tickets WHERE user_id = ?', 'SELECT COUNT(*) FROM tickets WHERE user_id = ?', [$userId], 'id DESC', $page, $perPage, fn ($t) => $this->present($t, false));
    }

    private function ticketForUser(int $userId, string $publicId, bool $lock = false): array
    {
        return $this->db->one('SELECT * FROM tickets WHERE public_id = ? AND user_id = ?' . ($lock ? ' FOR UPDATE' : ''), [$publicId, $userId]) ?? throw ApiException::notFound();
    }

    private function ticket(string $publicId, bool $lock = false): array
    {
        return $this->db->one('SELECT * FROM tickets WHERE public_id = ?' . ($lock ? ' FOR UPDATE' : ''), [$publicId]) ?? throw ApiException::notFound();
    }

    public function showForUser(int $userId, string $publicId): array
    {
        return $this->present($this->ticketForUser($userId, $publicId), true);
    }

    public function userMessage(int $userId, string $publicId, string $body, array $attachments): array
    {
        $this->restrictions->assertAllowed($userId, 'send_messages');
        $files = $this->attachments($attachments, 'user', $userId);
        $this->db->transaction(function () use ($userId, $publicId, $body, $files) {
            $t = $this->ticketForUser($userId, $publicId, true);
            if (!in_array($t['status'], ['pending', 'open'], true)) {
                throw ApiException::conflict('tickets.not_active');
            }
            $this->addMessage((int) $t['id'], 'user', $userId, $body, $files);
        });
        return $this->showForUser($userId, $publicId);
    }

    /** Close or cancel (user or staff). */
    public function finish(AuthContext|int $actor, string $publicId, string $to): array
    {
        $isUser = is_int($actor);
        $t = $this->db->transaction(function () use ($actor, $isUser, $publicId, $to) {
            $t = $isUser ? $this->ticketForUser($actor, $publicId, true) : $this->ticket($publicId, true);
            if (!in_array($t['status'], ['pending', 'open'], true)) {
                throw ApiException::conflict('tickets.not_active');
            }
            $actorType = $isUser ? 'user' : $actor->type;
            $actorId = $isUser ? $actor : $actor->id;
            $this->db->update('tickets', ['status' => $to, 'active_flag' => null, 'closed_at' => Clock::db(), 'closed_by_type' => $actorType, 'closed_by_id' => $actorId, 'updated_at' => Clock::db()], 'id = ?', [$t['id']]);
            $this->history((int) $t['id'], $t['status'], $to, $actorType, $actorId);
            $this->audit->log('tickets.' . $to, 'ticket', $t['id'], ['status' => $t['status']], ['status' => $to], [], $actorType, $actorId);
            return $t;
        });
        if (!$isUser) {
            $this->notifications->notifyUser((int) $t['user_id'], $to === 'closed' ? 'ticket_closed' : 'ticket_cancelled', ['title' => $t['title']], 'ticket', $t['public_id']);
        }
        return $isUser ? $this->showForUser($actor, $publicId) : $this->present($this->ticket($publicId), true, true);
    }

    // ---- staff --------------------------------------------------------------

    public function list(?string $status, ?int $categoryId, int $page, int $perPage): array
    {
        $w = ['1=1'];
        $p = [];
        if ($status) {
            $w[] = 'status = ?';
            $p[] = $status;
        }
        if ($categoryId) {
            $w[] = 'category_id = ?';
            $p[] = $categoryId;
        }
        $where = implode(' AND ', $w);
        return Paginator::paginate($this->db, "SELECT * FROM tickets WHERE $where", "SELECT COUNT(*) FROM tickets WHERE $where", $p, "FIELD(status,'pending','open','closed','cancelled'), updated_at ASC", $page, $perPage, fn ($t) => $this->present($t, false, true));
    }

    public function showForStaff(string $publicId): array
    {
        return $this->present($this->ticket($publicId), true, true);
    }

    public function accept(AuthContext $a, string $publicId): array
    {
        $t = $this->db->transaction(function () use ($a, $publicId) {
            $t = $this->ticket($publicId, true);
            if ($t['status'] !== 'pending') {
                throw ApiException::conflict('tickets.not_active');
            }
            $this->db->update('tickets', ['status' => 'open', 'opened_at' => Clock::db(), 'assigned_admin_id' => $a->id, 'updated_at' => Clock::db()], 'id = ?', [$t['id']]);
            $this->history((int) $t['id'], 'pending', 'open', $a->type, $a->id);
            $this->audit->log('tickets.accepted', 'ticket', $t['id']);
            return $t;
        });
        $this->notifications->notifyUser((int) $t['user_id'], 'ticket_opened', ['title' => $t['title']], 'ticket', $t['public_id']);
        return $this->showForStaff($publicId);
    }

    public function staffReply(AuthContext $a, string $publicId, string $body, array $attachments): array
    {
        $files = $this->attachments($attachments, 'admin', $a->id);
        $t = $this->db->transaction(function () use ($a, $publicId, $body, $files) {
            $t = $this->ticket($publicId, true);
            if (!in_array($t['status'], ['pending', 'open'], true)) {
                throw ApiException::conflict('tickets.not_active');
            }
            if ($t['status'] === 'pending') {
                $this->db->update('tickets', ['status' => 'open', 'opened_at' => Clock::db(), 'assigned_admin_id' => $a->id], 'id = ?', [$t['id']]);
                $this->history((int) $t['id'], 'pending', 'open', $a->type, $a->id);
            }
            $this->addMessage((int) $t['id'], $a->type, $a->id, $body, $files);
            $this->audit->log('tickets.replied', 'ticket', $t['id']);
            return $t;
        });
        $this->notifications->notifyUser((int) $t['user_id'], 'ticket_reply', ['title' => $t['title']], 'ticket', $t['public_id']);
        return $this->showForStaff($publicId);
    }

    /** Whether a staff member may see a file attached to a ticket (used by private file authorization). */
    public function fileTicketOwner(string $fileId): ?int
    {
        $uid = $this->db->value('SELECT t.user_id FROM ticket_attachments a JOIN ticket_messages m ON m.id = a.message_id JOIN tickets t ON t.id = m.ticket_id WHERE a.file_id = ? LIMIT 1', [$fileId]);
        return $uid !== null ? (int) $uid : null;
    }
}
