<?php

declare(strict_types=1);

namespace App\Modules\Results;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;

final class ResultController
{
    public function __construct(private readonly ResultService $results, private readonly SettlementService $settlements)
    {
    }

    private static function confirm(Request $r): void
    {
        if ($r->input('confirm') !== true) {
            throw new ApiException('errors.confirmation_required', 422, [], [], 'confirmation_required');
        }
    }

    public function show(Request $r): Response
    {
        return Response::ok('common.fetched', $this->results->get((string) $r->param('id'), true));
    }

    public function publicShow(Request $r): Response
    {
        return Response::ok('common.fetched', $this->results->get((string) $r->param('id'), false));
    }

    public function save(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['payload' => 'required|array']);
        return Response::ok('results.saved', $this->results->saveDraft($r->auth, (string) $r->param('id'), $v['payload']));
    }

    public function absences(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['user_ids' => 'required|array|min:1|max:200', 'absent' => 'required|bool']);
        return Response::ok('rooms.absent_marked', $this->results->markAbsence($r->auth, (string) $r->param('id'), array_map('strval', $v['user_ids']), $v['absent']));
    }

    public function publish(Request $r): Response
    {
        Validator::validate($r->all(), ['confirm' => 'required|bool']);
        self::confirm($r);
        return Response::ok('results.published', $this->results->publish($r->auth, (string) $r->param('id')));
    }

    public function correct(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['payload' => 'required|array', 'reason' => 'required|string|min:5|max:1000', 'confirm' => 'required|bool']);
        self::confirm($r);
        return Response::ok('results.corrected', $this->results->correct($r->auth, (string) $r->param('id'), $v['payload'], $v['reason']));
    }

    public function history(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->results->history((string) $r->param('id'))]);
    }

    public function preview(Request $r): Response
    {
        return Response::ok('results.preview', $this->settlements->preview((string) $r->param('id')));
    }

    public function finalize(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['preview_hash' => 'required|string|min:64|max:64', 'confirm' => 'required|bool']);
        self::confirm($r);
        return Response::ok('results.settled', $this->settlements->finalize($r->auth, (string) $r->param('id'), $v['preview_hash'], (string) $r->header('idempotency-key')));
    }

    public function settlements(Request $r): Response
    {
        return Response::ok('common.list', ['items' => $this->settlements->history((string) $r->param('id'))]);
    }
}
