<?php

declare(strict_types=1);

namespace App\Modules\Sessions;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Repositories\AdminRepository;
use App\Repositories\UserRepository;

final class SessionController
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly UserRepository $users,
        private readonly AdminRepository $admins,
    ) {
    }

    public function index(Request $r): Response
    {
        return Response::ok('sessions.list', $this->sessions->list($r->auth));
    }

    public function revoke(Request $r): Response
    {
        $this->sessions->revoke($r->auth, (string) $r->param('id'));
        return Response::ok('sessions.revoked');
    }

    public function revokeOthers(Request $r): Response
    {
        return Response::ok('sessions.revoked_others', ['revoked' => $this->sessions->revokeOthers($r->auth)]);
    }

    public function logoutAll(Request $r): Response
    {
        return Response::ok('auth.logged_out_all', ['revoked' => $this->sessions->logoutAll($r->auth)]);
    }

    public function pushToken(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['push_token' => 'nullable|string|max:512']);
        $this->sessions->setPushToken($r->auth, $v['push_token'] ?? null);
        return Response::ok('sessions.push_token_saved');
    }

    private function resolveAccount(string $type, string $publicId): int
    {
        $row = $type === 'user' ? $this->users->findByPublicId($publicId) : $this->admins->findByPublicId($publicId);
        if (!$row) {
            throw ApiException::notFound();
        }
        return (int) $row['id'];
    }

    public function ownerIndex(Request $r): Response
    {
        $v = Validator::validate($r->query, [
            'account_type' => 'required|in:user,admin',
            'account_id' => 'required|uuid',
            'include_revoked' => 'nullable|bool',
            'page' => 'nullable|int', 'per_page' => 'nullable|int',
        ]);
        $id = $this->resolveAccount($v['account_type'], $v['account_id']);
        return Response::ok('sessions.list', ['items' => $this->sessions->ownerList($v['account_type'], $id, (bool) ($v['include_revoked'] ?? false))]);
    }

    public function ownerRevoke(Request $r): Response
    {
        $this->sessions->ownerRevoke($r->auth, (string) $r->param('id'));
        return Response::ok('sessions.revoked');
    }

    public function ownerRevokeAccount(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['account_type' => 'required|in:user,admin', 'account_id' => 'required|uuid']);
        $id = $this->resolveAccount($v['account_type'], $v['account_id']);
        return Response::ok('sessions.revoked_others', ['revoked' => $this->sessions->ownerRevokeAccount($r->auth, $v['account_type'], $id)]);
    }
}
