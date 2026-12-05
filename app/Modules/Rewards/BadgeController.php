<?php

declare(strict_types=1);

namespace App\Modules\Rewards;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Repositories\UserRepository;

final class BadgeController
{
    public function __construct(private readonly BadgeService $badges, private readonly UserRepository $users)
    {
    }

    public function catalog(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->badges->catalog(false)]);
    }

    public function mine(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->badges->activeFor($r->auth->id)]);
    }

    public function adminCatalog(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->badges->catalog(true)]);
    }

    private const RULES = [
        'name' => 'required|string|min:2|max:100',
        'description' => 'nullable|string|max:1000',
        'category' => 'nullable|string|max:50',
        'image_file_id' => 'nullable|uuid',
        'expires_at' => 'nullable|date',
    ];

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), self::RULES);
        return Response::created('badges.created', $this->badges->create($r->auth, $v));
    }

    public function update(Request $r): Response
    {
        $rules = array_map(fn ($x) => str_replace('required|', 'nullable|', $x), self::RULES) + ['active' => 'nullable|bool'];
        $v = array_intersect_key(Validator::validate($r->all(), $rules), $r->all());
        return Response::ok('badges.updated', $this->badges->update((string) $r->param('id'), $v));
    }

    private function user(Request $r): array
    {
        return $this->users->findByPublicId((string) $r->param('id')) ?? throw ApiException::notFound();
    }

    public function grant(Request $r): Response
    {
        $u = $this->user($r);
        $v = Validator::validate($r->all(), ['badge_id' => 'required|uuid', 'reason' => 'nullable|string|max:500', 'expires_at' => 'nullable|date']);
        return Response::created('badges.granted', $this->badges->grant($r->auth, (int) $u['id'], $v['badge_id'], $v['reason'] ?? null, $v['expires_at'] ?? null));
    }

    public function revoke(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'required|string|min:3|max:500']);
        $this->badges->revoke($r->auth, (int) $r->param('id'), $v['reason']);
        return Response::ok('badges.revoked');
    }

    public function userHistory(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->badges->history((int) $this->user($r)['id'])]);
    }
}
