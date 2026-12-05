<?php

declare(strict_types=1);

namespace App\Modules\Owner;

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\CronRunner;

final class OwnerController
{
    public function __construct(
        private readonly OwnerSettingsService $settings,
        private readonly InstallService $installer,
        private readonly CronRunner $cron,
        private readonly Config $config,
    ) {
    }

    public function index(Request $r): Response
    {
        return Response::ok('settings.fetched', $this->settings->all($r->auth));
    }

    public function show(Request $r): Response
    {
        return Response::ok('settings.fetched', $this->settings->group($r->auth, (string) $r->param('group')));
    }

    public function update(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['values' => 'required|array', 'confirm_password' => 'nullable|string|max:200']);
        return Response::ok('settings.updated', $this->settings->update($r->auth, (string) $r->param('group'), $v['values'], $v['confirm_password'] ?? null));
    }

    public function modules(Request $r): Response
    {
        return Response::ok('settings.fetched', $this->settings->group($r->auth, 'modules'));
    }

    public function updateModules(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['values' => 'required|array', 'confirm_password' => 'required|string|max:200']);
        $this->settings->update($r->auth, 'modules', $v['values'], $v['confirm_password']);
        return Response::ok('settings.modules_updated', $this->settings->group($r->auth, 'modules'));
    }

    public function testSmtp(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['email' => 'required|email|max:254']);
        $this->settings->testSmtp($r->auth, $v['email']);
        return Response::ok('settings.smtp_test_ok');
    }

    /** One-time web installer (shared hosting without SSH). */
    public function install(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['owner_username' => 'required|string|max:64', 'owner_password' => 'required|string|max:200', 'owner_email' => 'required|email|max:254']);
        $res = $this->installer->webInstall((string) $r->header('x-install-token'), $v['owner_username'], $v['owner_password'], $v['owner_email']);
        return Response::created('install.done', $res);
    }

    /** Optional HTTP cron trigger for hosts that can only call URLs (token protected). */
    public function cron(Request $r): Response
    {
        $expected = (string) $this->config->get('cron.http_token', '');
        $given = (string) $r->header('x-cron-token');
        if (strlen($expected) < 16 || !hash_equals($expected, $given)) {
            throw new ApiException('errors.cron_forbidden', 403, [], [], 'cron_forbidden');
        }
        $tasks = array_filter(explode(',', (string) $r->queryParam('tasks', '')));
        $tasks = $tasks ? array_values(array_intersect($tasks, $this->cron->available())) : $this->cron->available();
        return Response::ok('cron.done', ['result' => $this->cron->run($tasks)]);
    }
}
