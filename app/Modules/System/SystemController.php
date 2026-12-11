<?php

declare(strict_types=1);

namespace App\Modules\System;

use App\Core\Clock;
use App\Core\Request;
use App\Core\Response;
use App\Services\SettingsService;

final class SystemController
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function health(Request $r): Response
    {
        return Response::ok('common.health', ['status' => 'ok', 'time' => Clock::now()->format('Y-m-d\TH:i:s\Z')]);
    }

    /** Public, non-sensitive app information for the client. */
    public function info(Request $r): Response
    {
        $modules = $this->settings->group('modules');
        return Response::ok('common.fetched', [
            'name' => $this->settings->get('app.name'),
            'logo_file_id' => $this->settings->get('app.logo_file_id'),
            'support_email' => $this->settings->get('app.support_email'),
            'display_timezone' => $this->settings->get('app.display_timezone'),
            'currency' => $this->settings->get('app.currency'),
            'maintenance' => $this->settings->bool('maintenance.enabled'),
            'modules' => $modules,
            'avatars' => $this->settings->get('avatars.allowed'),
            'avatar_frames' => array_map(fn ($f) => ['key' => $f['key'], 'name' => $f['name'] ?? $f['key'], 'animated' => (bool) ($f['animated'] ?? false), 'unlock_tier' => (int) ($f['unlock_tier'] ?? 1)], array_values(array_filter((array) $this->settings->get('avatars.frames', []), 'is_array'))),
            'server_time' => Clock::now()->format('Y-m-d\TH:i:s\Z'),
        ]);
    }
}
