<?php

declare(strict_types=1);

namespace App\Modules\Tickets;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

final class TicketController
{
    public function __construct(private readonly TicketService $tickets)
    {
    }

    public function categories(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->tickets->categories()]);
    }

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), [
            'category_id' => 'required|int|min:1',
            'title' => 'required|string|min:3|max:150',
            'body' => 'required|string|min:1|max:4000',
            'attachments' => 'nullable|array|max:5',
        ]);
        return Response::created('tickets.created', $this->tickets->create($r->auth->id, $v['category_id'], $v['title'], $v['body'], $v['attachments'] ?? []));
    }

    public function mine(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->tickets->mine($r->auth->id, $page, $per));
    }

    public function show(Request $r): Response
    {
        return Response::ok('common.fetched', $this->tickets->showForUser($r->auth->id, (string) $r->param('id')));
    }

    private static function messageRules(): array
    {
        return ['body' => 'required|string|min:1|max:4000', 'attachments' => 'nullable|array|max:5'];
    }

    public function message(Request $r): Response
    {
        $v = Validator::validate($r->all(), self::messageRules());
        return Response::ok('tickets.message_sent', $this->tickets->userMessage($r->auth->id, (string) $r->param('id'), $v['body'], $v['attachments'] ?? []));
    }

    public function cancel(Request $r): Response
    {
        return Response::ok('tickets.cancelled', $this->tickets->finish($r->auth->id, (string) $r->param('id'), 'cancelled'));
    }

    public function close(Request $r): Response
    {
        return Response::ok('tickets.closed', $this->tickets->finish($r->auth->id, (string) $r->param('id'), 'closed'));
    }

    public function adminIndex(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['status' => 'nullable|in:pending,open,cancelled,closed', 'category_id' => 'nullable|int', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        return Response::ok('common.list', $this->tickets->list($v['status'] ?? null, $v['category_id'] ?? null, $page, $per));
    }

    public function adminShow(Request $r): Response
    {
        return Response::ok('common.fetched', $this->tickets->showForStaff((string) $r->param('id')));
    }

    public function accept(Request $r): Response
    {
        return Response::ok('tickets.opened', $this->tickets->accept($r->auth, (string) $r->param('id')));
    }

    public function reply(Request $r): Response
    {
        $v = Validator::validate($r->all(), self::messageRules());
        return Response::ok('tickets.message_sent', $this->tickets->staffReply($r->auth, (string) $r->param('id'), $v['body'], $v['attachments'] ?? []));
    }

    public function adminClose(Request $r): Response
    {
        return Response::ok('tickets.closed', $this->tickets->finish($r->auth, (string) $r->param('id'), 'closed'));
    }

    public function adminCancel(Request $r): Response
    {
        return Response::ok('tickets.cancelled', $this->tickets->finish($r->auth, (string) $r->param('id'), 'cancelled'));
    }

    public function ownerCategories(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->tickets->categories(true)]);
    }

    public function createCategory(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['code' => 'required|string|max:32|regex:/^[a-z0-9_]+$/', 'name' => 'required|string|min:2|max:100', 'active' => 'nullable|bool', 'sort_order' => 'nullable|int|min:0|max:1000']);
        return Response::created('tickets.category_saved', $this->tickets->saveCategory(null, $v));
    }

    public function updateCategory(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['name' => 'nullable|string|min:2|max:100', 'active' => 'nullable|bool', 'sort_order' => 'nullable|int|min:0|max:1000']);
        return Response::ok('tickets.category_saved', $this->tickets->saveCategory((int) $r->param('id'), array_filter($v, fn ($x) => $x !== null)));
    }
}
