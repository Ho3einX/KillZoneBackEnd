<?php

declare(strict_types=1);

namespace App\Modules\Rankings;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Repositories\UserRepository;
use App\Support\Paginator;

final class RankingController
{
    public function __construct(
        private readonly RankService $ranks,
        private readonly ScoreService $scores,
        private readonly UserRepository $users,
    ) {
    }

    public function me(Request $r): Response
    {
        return Response::ok('common.fetched', $this->ranks->myRank($this->users->find($r->auth->id)));
    }

    public function tiers(Request $r): Response
    {
        return Response::ok('common.list', ['items' => array_map([RankService::class, 'presentTier'], $this->ranks->tiers())]);
    }

    public function leaderboard(Request $r): Response
    {
        return Response::ok('rankings.leaderboard', $this->ranks->leaderboard((int) $r->param('id')));
    }

    public function myHistory(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->scores->history($r->auth->id, $page, $per));
    }

    private function user(Request $r): array
    {
        return $this->users->findByPublicId((string) $r->param('id')) ?? throw ApiException::notFound();
    }

    public function adminHistory(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->scores->history((int) $this->user($r)['id'], $page, $per));
    }

    public function adjust(Request $r): Response
    {
        $u = $this->user($r);
        $v = Validator::validate($r->all(), ['delta' => 'required|int|min:-100000|max:100000', 'reason' => 'required|string|min:3|max:500']);
        return Response::ok('rankings.score_adjusted', $this->scores->manual($r->auth, (int) $u['id'], $v['delta'], $v['reason']));
    }

    public function replaceTiers(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['tiers' => 'required|array|min:1|max:50']);
        return Response::ok('rankings.tiers_updated', ['items' => $this->ranks->replaceTiers($v['tiers'])]);
    }
}
