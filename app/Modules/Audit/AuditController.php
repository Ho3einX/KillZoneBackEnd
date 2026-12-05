<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

final class AuditController
{
    public function __construct(private readonly AuditQueryService $audit)
    {
    }

    private const COMMON = ['from' => 'nullable|date', 'to' => 'nullable|date', 'page' => 'nullable|int', 'per_page' => 'nullable|int'];

    public function logs(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, self::COMMON + [
            'actor_type' => 'nullable|in:user,admin,owner,system',
            'actor_id' => 'nullable|int|min:1',
            'action' => 'nullable|string|max:100',
            'target_type' => 'nullable|string|max:50',
            'target_id' => 'nullable|string|max:64',
            'request_id' => 'nullable|string|max:64',
            'ip' => 'nullable|string|max:45',
        ]);
        return Response::ok('audit.list', $this->audit->logs($v, $page, $per));
    }

    public function securityEvents(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, self::COMMON + [
            'type' => 'nullable|string|max:64',
            'severity' => 'nullable|in:info,warning,critical',
            'ip' => 'nullable|string|max:45',
            'account_type' => 'nullable|in:user,admin',
            'acknowledged' => 'nullable|bool',
        ]);
        return Response::ok('audit.list', $this->audit->securityEvents($v, $page, $per));
    }

    public function acknowledge(Request $r): Response
    {
        $this->audit->acknowledge((int) $r->param('id'));
        return Response::ok('common.ok');
    }

    public function loginAttempts(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, self::COMMON + [
            'account_type' => 'nullable|in:admin,otp,refresh',
            'identifier' => 'nullable|string|max:254',
            'ip' => 'nullable|string|max:45',
            'success' => 'nullable|bool',
            'reason' => 'nullable|string|max:64',
        ]);
        return Response::ok('audit.list', $this->audit->loginAttempts($v, $page, $per));
    }
}
