<?php

declare(strict_types=1);

namespace App\Modules\Banners;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

final class BannerController
{
    public function __construct(private readonly BannerService $banners)
    {
    }

    private const RULES = [
        'title' => 'required|string|min:2|max:150',
        'description' => 'nullable|string|max:1000',
        'image_file_id' => 'nullable|uuid',
        'action_type' => 'nullable|in:none,external_url,internal_screen,room,tournament',
        'action_value' => 'nullable|string|max:2000',
        'starts_at' => 'nullable|date',
        'ends_at' => 'nullable|date',
        'sort_order' => 'nullable|int|min:0|max:10000',
    ];

    public function index(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->banners->active()]);
    }

    public function adminIndex(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->banners->list($page, $per));
    }

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), self::RULES);
        return Response::created('banners.created', $this->banners->create($r->auth, array_filter($v, fn ($x) => $x !== null)));
    }

    public function update(Request $r): Response
    {
        $rules = array_map(fn ($x) => str_replace('required|', 'nullable|', $x), self::RULES) + ['active' => 'nullable|bool'];
        $v = array_intersect_key(Validator::validate($r->all(), $rules), $r->all());
        return Response::ok('banners.updated', $this->banners->update((string) $r->param('id'), $v));
    }

    public function destroy(Request $r): Response
    {
        $this->banners->archive((string) $r->param('id'));
        return Response::ok('banners.deleted');
    }
}
