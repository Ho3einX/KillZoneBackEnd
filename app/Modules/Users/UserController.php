<?php

declare(strict_types=1);

namespace App\Modules\Users;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Repositories\UserRepository;
use App\Support\Paginator;

final class UserController
{
    public function __construct(
        private readonly UserService $users,
        private readonly RestrictionService $restrictions,
        private readonly UserRepository $repo,
        private readonly \App\Modules\Notifications\NotificationService $notifications,
    ) {
    }

    public function me(Request $r): Response
    {
        return Response::ok('users.profile', $this->users->me($r->auth->id));
    }

    public function updateMe(Request $r): Response
    {
        // Allowlist: email, codm_uid, status, score, card fields are not self-editable here.
        $v = Validator::validate($r->all(), [
            'codm_username' => 'nullable|string|min:2|max:32',
            'phone' => 'nullable|phone',
            'display_name' => 'nullable|string|min:2|max:32',
        ]);
        $v = array_filter($v, fn ($x) => $x !== null);
        return Response::ok('users.profile_updated', $v ? $this->users->updateProfile($r->auth->id, $v) : $this->users->me($r->auth->id));
    }

    public function privacy(Request $r): Response
    {
        $rules = [];
        foreach (array_keys($this->users->privacyDefaults()) as $k) {
            $rules[$k] = 'nullable|bool';
        }
        $v = array_filter(Validator::validate($r->all(), $rules), fn ($x) => $x !== null);
        return Response::ok('users.privacy_updated', $this->users->updatePrivacy($r->auth->id, $v));
    }

    public function avatar(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['avatar' => 'required|string|max:64']);
        return Response::ok('users.avatar_updated', $this->users->setAvatar($r->auth->id, $v['avatar']));
    }

    /** Frames catalog with the caller's unlock state, choice and the frame others see. */
    public function frames(Request $r): Response
    {
        return Response::ok('common.fetched', $this->users->frames($r->auth->id));
    }

    /** Choose a frame: a catalog key the rank unlocks, `auto` or `none`. */
    public function frame(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['frame' => 'required|string|max:64']);
        return Response::ok('users.frame_updated', $this->users->setFrame($r->auth->id, $v['frame']));
    }

    public function myRestrictions(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->restrictions->history($r->auth->id, false)]);
    }

    public function publicProfile(Request $r): Response
    {
        return Response::ok('users.public_profile', $this->users->publicProfile((string) $r->param('id')));
    }

    // ---- staff --------------------------------------------------------------

    public function adminIndex(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, [
            'q' => 'nullable|string|max:100',
            'status' => 'nullable|in:' . implode(',', UserService::STATUSES),
            'sort' => 'nullable|in:newest,oldest,score',
            'page' => 'nullable|int', 'per_page' => 'nullable|int',
        ]);
        return Response::ok('common.list', $this->users->search($v, $page, $per));
    }

    public function adminShow(Request $r): Response
    {
        $u = $this->users->findByPublicIdOrFail((string) $r->param('id'));
        $data = UserPresenter::admin($u);
        $data['restrictions'] = $this->restrictions->history((int) $u['id'], false);
        return Response::ok('common.fetched', $data);
    }

    public function adminStatus(Request $r): Response
    {
        $u = $this->users->findByPublicIdOrFail((string) $r->param('id'));
        $v = Validator::validate($r->all(), [
            'status' => 'required|in:' . implode(',', UserService::STATUSES),
            'reason' => 'required|string|min:3|max:500',
            'ends_at' => 'nullable|date',
        ]);
        return Response::ok('users.status_changed', $this->users->changeStatus($r->auth, $u, $v['status'], $v['reason'], $v['ends_at'] ?? null));
    }

    public function adminRestrictions(Request $r): Response
    {
        $u = $this->users->findByPublicIdOrFail((string) $r->param('id'));
        return Response::ok('common.list', ['items' => $this->restrictions->history((int) $u['id'], true)]);
    }

    public function adminAddRestriction(Request $r): Response
    {
        $u = $this->users->findByPublicIdOrFail((string) $r->param('id'));
        $v = Validator::validate($r->all(), [
            'type' => 'required|string|max:64',
            'reason' => 'required|string|min:3|max:1000',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date',
        ]);
        $res = $this->restrictions->add((int) $u['id'], $v['type'], $v['reason'], $v['ends_at'] ?? null, $r->auth->id, $v['starts_at'] ?? null);
        $this->notifications->notifyUser((int) $u['id'], 'restriction_added', ['capability' => $res['type_label']], 'profile', null);
        return Response::created('users.restriction_added', $res);
    }

    public function adminLiftRestriction(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'nullable|string|max:1000']);
        return Response::ok('users.restriction_lifted', $this->restrictions->lift((int) $r->param('id'), $r->auth->id, $v['reason'] ?? null));
    }

    public function restrictionTypes(Request $r): Response
    {
        $types = array_map(fn ($c) => ['code' => $c, 'label' => \App\Core\Lang::label('restriction_type', $c)], \App\Modules\Admins\PermissionCatalog::RESTRICTION_TYPES);
        return Response::ok('common.list', ['items' => $types]);
    }
}
