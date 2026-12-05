<?php

declare(strict_types=1);

namespace App\Modules\Withdrawals;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Paginator;

final class WithdrawalController
{
    public function __construct(private readonly WithdrawalService $withdrawals)
    {
    }

    public function store(Request $r): Response
    {
        $v = Validator::validate($r->all(), [
            'amount' => 'required|int|min:1',
            'card_number' => 'nullable|card',
            'card_holder' => 'nullable|string|min:3|max:100',
        ]);
        $dest = null;
        if (!empty($v['card_number'])) {
            if (empty($v['card_holder'])) {
                throw \App\Core\ValidationException::field('card_holder', 'validation.required');
            }
            $dest = ['card_number' => $v['card_number'], 'card_holder' => $v['card_holder']];
        }
        return Response::created('withdrawals.created', $this->withdrawals->request($r->auth->id, $v['amount'], $dest));
    }

    public function mine(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        return Response::ok('common.list', $this->withdrawals->mine($r->auth->id, $page, $per));
    }

    public function cancel(Request $r): Response
    {
        return Response::ok('withdrawals.cancelled', $this->withdrawals->transition($r->auth->id, (string) $r->param('id'), 'cancelled'));
    }

    public function adminIndex(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['status' => 'nullable|in:pending,approved,processing,completed,rejected,cancelled', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        return Response::ok('common.list', $this->withdrawals->list($v['status'] ?? null, $page, $per));
    }

    public function adminShow(Request $r): Response
    {
        return Response::ok('common.fetched', $this->withdrawals->find((string) $r->param('id')));
    }

    public function destination(Request $r): Response
    {
        return Response::ok('common.fetched', $this->withdrawals->revealDestination($r->auth, (string) $r->param('id')));
    }

    public function approve(Request $r): Response
    {
        return Response::ok('withdrawals.approved', $this->withdrawals->transition($r->auth, (string) $r->param('id'), 'approved'));
    }

    public function reject(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'required|string|min:3|max:500']);
        return Response::ok('withdrawals.rejected', $this->withdrawals->transition($r->auth, (string) $r->param('id'), 'rejected', $v['reason']));
    }

    public function processing(Request $r): Response
    {
        return Response::ok('withdrawals.processing', $this->withdrawals->transition($r->auth, (string) $r->param('id'), 'processing'));
    }

    public function complete(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['payout_reference' => 'nullable|string|max:64']);
        return Response::ok('withdrawals.completed', $this->withdrawals->transition($r->auth, (string) $r->param('id'), 'completed', null, $v['payout_reference'] ?? null));
    }
}
