<?php

declare(strict_types=1);

namespace App\Modules\AppUpdates;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

final class AppUpdateController
{
    public function __construct(private readonly AppUpdateService $updates)
    {
    }

    /** Is there a newer build than the caller's, is it mandatory, and what changed. */
    public function check(Request $r): Response
    {
        $v = Validator::validate(
            ['platform' => $r->queryParam('platform', 'android'), 'build' => $r->queryParam('build')],
            ['platform' => 'nullable|in:android,ios', 'build' => 'required|int|min:0|max:2100000000']
        );
        return Response::ok('app_updates.checked', $this->updates->check((string) ($v['platform'] ?? 'android'), (int) $v['build']));
    }

    public function adminIndex(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $platform = $r->queryParam('platform');
        return Response::ok('common.list', $this->updates->list(is_string($platform) && $platform !== '' ? $platform : null, $page, $per));
    }

    private const RULES = [
        'platform' => 'nullable|in:android,ios',
        'version_name' => 'required|string|min:1|max:32|regex:/^[0-9A-Za-z.\-+]+$/',
        'build_number' => 'required|int|min:1|max:2100000000',
        'min_supported_build' => 'nullable|int|min:0|max:2100000000',
        'is_mandatory' => 'nullable|bool',
        'title' => 'nullable|string|max:150',
        'release_notes' => 'required|string|min:2|max:5000',
        'download_url' => 'required|url',
        'file_size' => 'nullable|int|min:1|max:2000000000',
        'sha256' => 'nullable|string|regex:/^[0-9a-fA-F]{64}$/',
        'published' => 'nullable|bool',
    ];

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), self::RULES);
        return Response::created('app_updates.created', $this->updates->create($r->auth, array_filter($v, fn ($x) => $x !== null)));
    }

    public function update(Request $r): Response
    {
        $rules = array_map(fn ($x) => str_replace('required|', 'nullable|', $x), self::RULES);
        unset($rules['platform'], $rules['build_number']);
        $v = array_intersect_key(Validator::validate($r->all(), $rules), $r->all());
        return Response::ok('app_updates.updated', $this->updates->update((string) $r->param('id'), $v));
    }

    public function destroy(Request $r): Response
    {
        $this->updates->archive((string) $r->param('id'));
        return Response::ok('app_updates.deleted');
    }
}
