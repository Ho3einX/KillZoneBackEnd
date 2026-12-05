<?php

declare(strict_types=1);

namespace App\Modules\Seasons;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

final class SeasonController
{
    public function __construct(private readonly SeasonService $seasons)
    {
    }

    public function current(Request $r): Response
    {
        return Response::ok('seasons.current', $this->seasons->current());
    }

    public function archive(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->seasons->archive($page, $per));
    }

    public function leaderboard(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['tier_id' => 'nullable|int|min:1', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        return Response::ok('rankings.leaderboard', $this->seasons->archivedLeaderboard((int) $r->param('id'), $v['tier_id'] ?? null, $page, $per));
    }

    public function rollover(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['confirm' => 'required|bool', 'season_id' => 'required|int|min:1']);
        if ($v['confirm'] !== true) {
            throw new ApiException('errors.confirmation_required', 422, [], [], 'confirmation_required');
        }
        return Response::ok('seasons.rolled_over', $this->seasons->rollover('manual', $r->auth->id, $v['season_id']));
    }

    public function config(Request $r): Response
    {
        return Response::ok('seasons.current', $this->seasons->current());
    }

    public function updateConfig(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['length_days' => 'required|int|min:1|max:365', 'auto_rollover' => 'required|bool', 'apply_to_current' => 'nullable|bool']);
        return Response::ok('seasons.config_updated', $this->seasons->updateConfig($v['length_days'], $v['auto_rollover'], (bool) ($v['apply_to_current'] ?? false)));
    }
}
