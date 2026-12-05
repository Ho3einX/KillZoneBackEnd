<?php

declare(strict_types=1);

namespace App\Modules\Admins;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Repositories\AdminRepository;
use App\Support\Paginator;

final class AdminController
{
    public function __construct(
        private readonly AdminService $admins,
        private readonly RoleService $roles,
        private readonly AdminRepository $repo,
    ) {
    }

    /** Current staff account (Admin or Owner). */
    public function me(Request $r): Response
    {
        return Response::ok('common.fetched', $this->admins->present($this->repo->find($r->auth->id)));
    }

    public function index(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['status' => 'nullable|in:active,disabled', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        return Response::ok('common.list', $this->admins->list($page, $per, $v['status'] ?? null));
    }

    public function show(Request $r): Response
    {
        return Response::ok('common.fetched', $this->admins->present($this->admins->findTarget((string) $r->param('id'))));
    }

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['email' => 'required|string|max:254|email', 'role_id' => 'nullable|int|min:1']);
        return Response::created('admins.created', $this->admins->create($r->auth, $v['email'], $v['role_id'] ?? null));
    }

    public function update(Request $r): Response
    {
        $target = $this->admins->findTarget((string) $r->param('id'));
        $v = Validator::validate($r->all(), ['role_id' => 'nullable|int|min:1']);
        return Response::ok('admins.updated', $this->admins->update($r->auth, $target, $v));
    }

    public function disable(Request $r): Response
    {
        $target = $this->admins->findTarget((string) $r->param('id'));
        return Response::ok('admins.disabled', $this->admins->setStatus($r->auth, $target, 'disabled'));
    }

    public function enable(Request $r): Response
    {
        $target = $this->admins->findTarget((string) $r->param('id'));
        return Response::ok('admins.enabled', $this->admins->setStatus($r->auth, $target, 'active'));
    }

    public function resetPassword(Request $r): Response
    {
        $target = $this->admins->findTarget((string) $r->param('id'));
        $this->admins->resetPassword($r->auth, $target);
        return Response::ok('admins.password_reset');
    }

    public function permissions(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->roles->permissionCatalog()]);
    }

    public function roles(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->roles->list()]);
    }

    public function storeRole(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['name' => 'required|string|min:2|max:100', 'description' => 'nullable|string|max:500', 'permissions' => 'required|array|max:100']);
        return Response::created('admins.role_created', $this->roles->create($v['name'], $v['description'] ?? null, $v['permissions']));
    }

    public function updateRole(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['name' => 'nullable|string|min:2|max:100', 'description' => 'nullable|string|max:500', 'permissions' => 'nullable|array|max:100']);
        $v = array_filter($v, fn ($x) => $x !== null);
        return Response::ok('admins.role_updated', $this->roles->update((int) $r->param('id'), $v));
    }

    public function deleteRole(Request $r): Response
    {
        $this->roles->delete((int) $r->param('id'));
        return Response::ok('admins.role_deleted');
    }
}
