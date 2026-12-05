<?php

declare(strict_types=1);

namespace App\Modules\Rooms;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

/** Staff room management (permission-checked per route). */
final class AdminRoomController
{
    public function __construct(
        private readonly RoomService $rooms,
        private readonly RoomRegistrationService $registrations,
        private readonly RoomInvitationService $invitations,
    ) {
    }

    private const RULES = [
        'kind' => 'nullable|in:room,tournament',
        'game_type' => 'required|in:battle_royale,multiplayer',
        'team_format' => 'required|in:solo,duo,squad',
        'player_capacity' => 'required|int|min:1|max:1000',
        'entry_fee' => 'required|int|min:0|max:100000000',
        'platform_fee_bps' => 'nullable|int|min:0|max:10000',
        'payout_model' => 'required|in:none,team_placement,individual,kill_based',
        'payout_config' => 'nullable|array',
        'refund_policy' => 'nullable|array',
        'description' => 'nullable|string|max:5000',
        'rules' => 'nullable|string|max:10000',
        'image_file_id' => 'nullable|uuid',
        'start_mode' => 'required|in:manual,scheduled',
        'start_at' => 'nullable|date',
        'registration_deadline' => 'nullable|date',
        'publish' => 'nullable|bool',
    ];

    public function index(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->rooms->list(RoomController::listFilters($r), $page, $per, true));
    }

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), self::RULES);
        $publish = (bool) ($v['publish'] ?? false);
        unset($v['publish']);
        $v = array_filter($v, fn ($x) => $x !== null);
        return Response::created('rooms.created', $this->rooms->create($r->auth, $v, $publish));
    }

    public function show(Request $r): Response
    {
        return Response::ok('common.fetched', $this->rooms->detail((string) $r->param('id'), $r->auth));
    }

    public function update(Request $r): Response
    {
        $rules = array_map(fn ($rule) => str_replace('required|', 'nullable|', $rule), self::RULES);
        unset($rules['publish']);
        $v = Validator::validate($r->all(), $rules);
        $v = array_intersect_key($v, $r->all());
        return Response::ok('rooms.updated', $this->rooms->update($r->auth, (string) $r->param('id'), $v));
    }

    public function publish(Request $r): Response
    {
        return Response::ok('rooms.published', $this->rooms->publish($r->auth, (string) $r->param('id')));
    }

    public function lock(Request $r): Response
    {
        return Response::ok('rooms.locked', $this->rooms->lock($r->auth, (string) $r->param('id')));
    }

    public function start(Request $r): Response
    {
        return Response::ok('rooms.started', $this->rooms->start((string) $r->param('id'), $r->auth->type, $r->auth->id, 'manual_start'));
    }

    public function complete(Request $r): Response
    {
        return Response::ok('rooms.completed', $this->rooms->complete($r->auth, (string) $r->param('id')));
    }

    public function cancel(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'required|string|min:3|max:500', 'confirm' => 'required|bool']);
        if ($v['confirm'] !== true) {
            throw new ApiException('errors.confirmation_required', 422, [], [], 'confirmation_required');
        }
        return Response::ok('rooms.cancelled', $this->registrations->cancelRoom($r->auth, (string) $r->param('id'), $v['reason']));
    }

    public function slots(Request $r): Response
    {
        return Response::ok('common.fetched', $this->rooms->slots((string) $r->param('id'), true));
    }

    public function participants(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->rooms->participants((string) $r->param('id'))]);
    }

    public function removeParticipant(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'required|string|min:3|max:500']);
        return Response::ok('rooms.participant_removed', $this->registrations->adminRemove($r->auth, (string) $r->param('id'), (string) $r->param('uid'), $v['reason']));
    }

    public function invite(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['user_id' => 'required|uuid', 'slot_number' => 'nullable|int|min:1']);
        return Response::created('rooms.invitation_sent', $this->invitations->inviteDirect($r->auth, (string) $r->param('id'), $v['user_id'], $v['slot_number'] ?? null));
    }
}
