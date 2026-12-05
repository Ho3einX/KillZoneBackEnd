<?php

declare(strict_types=1);

namespace App\Modules\Teams;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;

final class TeamController
{
    public function __construct(private readonly TeamService $teams)
    {
    }

    public function mine(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->teams->mine($r->auth->id)]);
    }

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['name' => 'required|string|min:2|max:32', 'size' => 'required|int|in:2,4']);
        return Response::created('teams.created', $this->teams->create($r->auth->id, $v['name'], $v['size']));
    }

    public function show(Request $r): Response
    {
        return Response::ok('common.fetched', $this->teams->present($this->teams->findByPublicId((string) $r->param('id')), $r->auth->id));
    }

    public function join(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['invite_code' => 'required|string|min:4|max:16']);
        return Response::created('teams.join_requested', $this->teams->requestJoin($r->auth->id, $v['invite_code']));
    }

    public function joinRequests(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->teams->joinRequests((string) $r->param('id'), $r->auth->id)]);
    }

    public function approveJoin(Request $r): Response
    {
        return Response::ok('teams.join_approved', $this->teams->decideJoin((string) $r->param('id'), (int) $r->param('rid'), $r->auth->id, true));
    }

    public function rejectJoin(Request $r): Response
    {
        return Response::ok('teams.join_rejected', $this->teams->decideJoin((string) $r->param('id'), (int) $r->param('rid'), $r->auth->id, false));
    }

    public function regenerateCode(Request $r): Response
    {
        return Response::ok('teams.updated', $this->teams->regenerateInviteCode((string) $r->param('id'), $r->auth->id));
    }

    public function transferLeader(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['user_id' => 'required|uuid']);
        return Response::ok('teams.leader_transferred', $this->teams->transferLeader((string) $r->param('id'), $r->auth->id, $v['user_id']));
    }

    public function removeMember(Request $r): Response
    {
        return Response::ok('teams.member_removed', $this->teams->removeMember((string) $r->param('id'), $r->auth->id, (string) $r->param('uid')));
    }

    public function leave(Request $r): Response
    {
        $res = $this->teams->leave((string) $r->param('id'), $r->auth->id);
        $key = $res['message_key'];
        unset($res['message_key']);
        return Response::ok($key, $res);
    }

    public function leaveRequests(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->teams->leaveRequests((string) $r->param('id'), $r->auth->id)]);
    }

    public function approveLeave(Request $r): Response
    {
        $this->teams->decideLeave((string) $r->param('id'), (int) $r->param('rid'), $r->auth->id, true);
        return Response::ok('teams.leave_approved');
    }

    public function rejectLeave(Request $r): Response
    {
        $this->teams->decideLeave((string) $r->param('id'), (int) $r->param('rid'), $r->auth->id, false);
        return Response::ok('common.ok');
    }

    public function destroy(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['confirm_name' => 'required|string|max:64']);
        $this->teams->delete((string) $r->param('id'), $r->auth->id, $v['confirm_name']);
        return Response::ok('teams.deleted');
    }
}
