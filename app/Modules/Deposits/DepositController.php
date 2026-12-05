<?php

declare(strict_types=1);

namespace App\Modules\Deposits;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

final class DepositController
{
    public function __construct(private readonly DepositService $deposits)
    {
    }

    public function info(Request $r): Response
    {
        return Response::ok('deposits.info', $this->deposits->info());
    }

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), [
            'amount' => 'required|int|min:1',
            'transfer_reference' => 'required|string|min:4|max:64|regex:/^[A-Za-z0-9\-\s]+$/',
            'source_card_last4' => 'nullable|digits_between:4,4',
            'transferred_at' => 'nullable|date',
            'receipt_file_id' => 'required|uuid',
            'note' => 'nullable|string|max:500',
        ]);
        return Response::created('deposits.created', $this->deposits->create($r->auth->id, $v));
    }

    public function mine(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->deposits->mine($r->auth->id, $page, $per));
    }

    public function show(Request $r): Response
    {
        return Response::ok('common.fetched', $this->deposits->findForUser($r->auth->id, (string) $r->param('id')));
    }

    public function adminIndex(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['status' => 'nullable|in:pending,approved,rejected', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        return Response::ok('common.list', $this->deposits->list($v['status'] ?? null, $page, $per));
    }

    public function adminShow(Request $r): Response
    {
        return Response::ok('common.fetched', $this->deposits->find((string) $r->param('id')));
    }

    public function approve(Request $r): Response
    {
        return Response::ok('deposits.approved', $this->deposits->approve($r->auth, (string) $r->param('id')));
    }

    public function reject(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'required|string|min:3|max:500']);
        return Response::ok('deposits.rejected', $this->deposits->reject($r->auth, (string) $r->param('id'), $v['reason']));
    }
}
