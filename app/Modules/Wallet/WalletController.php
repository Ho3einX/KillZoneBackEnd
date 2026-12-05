<?php

declare(strict_types=1);

namespace App\Modules\Wallet;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Repositories\UserRepository;
use App\Support\Paginator;

final class WalletController
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly CardService $cards,
        private readonly UserRepository $users,
    ) {
    }

    public function balance(Request $r): Response
    {
        return Response::ok('wallet.balance', $this->wallets->balance($r->auth->id));
    }

    public function transactions(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['type' => 'nullable|in:deposit,withdrawal_reservation,withdrawal_release,withdrawal_payout,room_entry_fee,refund,prize,kill_reward,admin_adjustment,reversal', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        return Response::ok('wallet.history', $this->wallets->history($r->auth->id, $v['type'] ?? null, $page, $per));
    }

    public function card(Request $r): Response
    {
        return Response::ok('common.fetched', $this->cards->current($r->auth->id));
    }

    public function submitCard(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['card_number' => 'required|card', 'card_holder' => 'required|string|min:3|max:100', 'confirm' => 'required|bool']);
        $res = $this->cards->submit($r->auth->id, $v['card_number'], $v['card_holder'], $v['confirm']);
        $key = $res['message_key'];
        unset($res['message_key']);
        return Response::ok($key, $res);
    }

    // ---- staff ---------------------------------------------------------------

    private function user(Request $r): array
    {
        return $this->users->findByPublicId((string) $r->param('id')) ?? throw ApiException::notFound();
    }

    public function adminUserWallet(Request $r): Response
    {
        $u = $this->user($r);
        [$page, $per] = Paginator::params($r);
        return Response::ok('wallet.balance', ['balance' => $this->wallets->balance((int) $u['id']), 'transactions' => $this->wallets->history((int) $u['id'], null, $page, $per)]);
    }

    public function adjust(Request $r): Response
    {
        $u = $this->user($r);
        $v = Validator::validate($r->all(), ['amount' => 'required|int|min:-1000000000|max:1000000000', 'reason' => 'required|string|min:5|max:500']);
        return Response::ok('wallet.adjusted', $this->wallets->adjust($r->auth, (int) $u['id'], $v['amount'], $v['reason'], (string) $r->header('idempotency-key')));
    }

    public function report(Request $r): Response
    {
        $v = Validator::validate($r->query, ['from' => 'nullable|date', 'to' => 'nullable|date']);
        return Response::ok('finance.report', $this->wallets->report($v['from'] ?? null, $v['to'] ?? null));
    }

    public function reconcile(Request $r): Response
    {
        return Response::ok('wallet.reconcile_ok', $this->wallets->reconcile());
    }

    public function cardRequests(Request $r): Response
    {
        [$page, $per] = Paginator::params($r);
        $v = Validator::validate($r->query, ['status' => 'nullable|in:pending,approved,rejected', 'page' => 'nullable|int', 'per_page' => 'nullable|int']);
        return Response::ok('common.list', $this->cards->listRequests($v['status'] ?? 'pending', $page, $per));
    }

    public function approveCard(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'nullable|string|max:500']);
        $this->cards->decide($r->auth, (int) $r->param('id'), true, $v['reason'] ?? null);
        return Response::ok('wallet.card_change_approved');
    }

    public function rejectCard(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['reason' => 'required|string|min:3|max:500']);
        $this->cards->decide($r->auth, (int) $r->param('id'), false, $v['reason']);
        return Response::ok('wallet.card_change_rejected');
    }
}
