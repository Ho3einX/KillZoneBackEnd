<?php

declare(strict_types=1);

namespace App\Modules\Announcements;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Repositories\UserRepository;
use App\Support\Paginator;

final class AnnouncementController
{
    public function __construct(private readonly AnnouncementService $announcements, private readonly UserRepository $users)
    {
    }

    public function index(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->announcements->forUser($this->users->find($r->auth->id))]);
    }

    public function adminIndex(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->announcements->list($page, $per));
    }

    private const RULES = [
        'title' => 'required|string|min:2|max:200',
        'body' => 'required|string|min:2|max:5000',
        'audience' => 'nullable|in:all_users,rank_tier,staff',
        'audience_value' => 'nullable|string|max:64',
        'image_file_id' => 'nullable|uuid',
        'starts_at' => 'nullable|date',
        'ends_at' => 'nullable|date',
        'notify' => 'nullable|bool',
    ];

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), self::RULES);
        return Response::created('announcements.created', $this->announcements->create($r->auth, array_filter($v, fn ($x) => $x !== null)));
    }

    public function update(Request $r): Response
    {
        $rules = array_map(fn ($x) => str_replace('required|', 'nullable|', $x), self::RULES);
        unset($rules['notify'], $rules['audience'], $rules['audience_value']);
        $rules['active'] = 'nullable|bool';
        $v = array_intersect_key(Validator::validate($r->all(), $rules), $r->all());
        return Response::ok('announcements.updated', $this->announcements->update((string) $r->param('id'), $v));
    }

    public function destroy(Request $r): Response
    {
        $this->announcements->archive((string) $r->param('id'));
        return Response::ok('announcements.deleted');
    }
}
