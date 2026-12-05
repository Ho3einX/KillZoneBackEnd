<?php

declare(strict_types=1);

namespace App\Modules\Rooms;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

/** Player-facing room endpoints. */
final class RoomController
{
    public function __construct(
        private readonly RoomService $rooms,
        private readonly RoomRegistrationService $registrations,
        private readonly RoomInvitationService $invitations,
    ) {
    }

    public static function listFilters(Request $r): array
    {
        $v = Validator::validate($r->query, [
            'game_type' => 'nullable|in:battle_royale,multiplayer',
            'team_format' => 'nullable|in:solo,duo,squad',
            'kind' => 'nullable|in:room,tournament',
            'paid' => 'nullable|bool',
            'status' => 'nullable|string|max:100',
            'q' => 'nullable|string|max:100',
            'sort' => 'nullable|in:start_at,newest,fee_asc,fee_desc',
            'page' => 'nullable|int', 'per_page' => 'nullable|int',
        ]);
        return $v;
    }

    public function index(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->rooms->list(self::listFilters($r), $page, $per, false));
    }

    public function show(Request $r): Response
    {
        return Response::ok('common.fetched', $this->rooms->detail((string) $r->param('id'), $r->auth));
    }

    public function slots(Request $r): Response
    {
        return Response::ok('common.fetched', $this->rooms->slots((string) $r->param('id'), false));
    }

    public function register(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['slot_number' => 'nullable|int|min:1', 'seat_number' => 'nullable|int|min:1']);
        $res = $this->registrations->registerSolo($r->auth->id, (string) $r->param('id'), $v['slot_number'] ?? null, $v['seat_number'] ?? null);
        return Response::created('rooms.registered', $res);
    }

    public function leave(Request $r): Response
    {
        return Response::ok('rooms.registration_cancelled', $this->registrations->leave($r->auth->id, (string) $r->param('id')));
    }

    public function move(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['slot_number' => 'required|int|min:1', 'seat_number' => 'required|int|min:1']);
        return Response::ok('rooms.seat_changed', $this->registrations->move($r->auth->id, (string) $r->param('id'), $v['slot_number'], $v['seat_number']));
    }

    public function teamRegistration(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['team_id' => 'required|uuid', 'slot_number' => 'required|int|min:1']);
        return Response::created('rooms.team_registration_sent', $this->invitations->requestTeamRegistration($r->auth->id, (string) $r->param('id'), $v['team_id'], $v['slot_number']));
    }

    public function inviteMember(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['team_id' => 'required|uuid', 'user_id' => 'required|uuid', 'slot_number' => 'nullable|int|min:1']);
        return Response::created('rooms.invitation_sent', $this->invitations->inviteTeamMember($r->auth->id, (string) $r->param('id'), $v['team_id'], $v['user_id'], $v['slot_number'] ?? null));
    }

    public function myInvitations(Request $r): Response
    {
        $v = Validator::validate($r->query, ['pending' => 'nullable|bool']);
        return Response::ok('common.list', ['items' => $this->invitations->mine($r->auth->id, (bool) ($v['pending'] ?? true))]);
    }

    public function acceptInvitation(Request $r): Response
    {
        $res = $this->invitations->accept($r->auth->id, (string) $r->param('id'));
        if ($res['status'] === 'accepted') {
            return Response::ok('rooms.invitation_accepted', $res);
        }
        if ($res['status'] === 'failed') {
            return new Response(422, [
                'success' => false,
                'message' => __('rooms.invitation_failed', ['reason' => $res['fail_reason_label']]),
                'data' => $res,
                'errors' => null,
                'code' => $res['fail_reason'],
            ]);
        }
        throw \App\Core\ApiException::conflict('rooms.invitation_not_pending');
    }

    public function rejectInvitation(Request $r): Response
    {
        return Response::ok('rooms.invitation_rejected', $this->invitations->reject($r->auth->id, (string) $r->param('id')));
    }

    public function myRooms(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->rooms->myActiveRooms($r->auth->id)]);
    }
}
