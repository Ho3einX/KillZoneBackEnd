<?php

declare(strict_types=1);

namespace App\Modules\Security;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

/** Owner IP blocklist management. */
final class SecurityController
{
    public function __construct(private readonly IpBlockService $blocks)
    {
    }

    public function index(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['active' => 'nullable|bool', 'ip' => 'nullable|string|max:45', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        return Response::ok('common.list', $this->blocks->list($page, $per, (bool) ($v['active'] ?? false), $v['ip'] ?? null));
    }

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['ip' => 'required|string|max:45', 'reason' => 'required|string|min:3|max:500', 'expires_at' => 'nullable|date']);
        return Response::created('security.ip_blocked', $this->blocks->block($v['ip'], $v['reason'], $v['expires_at'] ?? null, $r->auth->id, $r->ip()));
    }

    public function destroy(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'nullable|string|max:500']);
        $this->blocks->unblock((int) $r->param('id'), $r->auth->id, $v['reason'] ?? null);
        return Response::ok('security.ip_unblocked');
    }
}
