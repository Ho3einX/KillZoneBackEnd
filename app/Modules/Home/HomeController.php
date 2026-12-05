<?php

declare(strict_types=1);

namespace App\Modules\Home;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Modules\Deposits\DepositService;
use App\Modules\Rankings\RankService;

final class HomeController
{
    public function __construct(private readonly HomeService $home, private readonly DepositService $deposits, private readonly RankService $ranks)
    {
    }

    public function dashboard(Request $r): Response
    {
        return Response::ok('home.dashboard', $this->home->dashboard($r->auth->id));
    }

    public function latestDeposits(Request $r): Response
    {
        $v = Validator::validate($r->query, ['limit' => 'nullable|int|min:1|max:50']);
        return Response::ok('common.list', ['items' => $this->deposits->latestPublic($v['limit'] ?? 20)]);
    }

    public function topPlayers(Request $r): Response
    {
        $v = Validator::validate($r->query, ['per_tier' => 'nullable|int|min:1|max:30']);
        return Response::ok('common.list', ['items' => $this->ranks->topPlayers($v['per_tier'] ?? 5)]);
    }

    public function rooms(Request $r): Response
    {
        $v = Validator::validate($r->query, ['per_group' => 'nullable|int|min:1|max:20']);
        return Response::ok('common.list', $this->home->availableRoomsGrouped($v['per_group'] ?? 5));
    }

    public function ownerDashboard(Request $r): Response
    {
        return Response::ok('home.owner_dashboard', $this->home->ownerSummary());
    }
}
