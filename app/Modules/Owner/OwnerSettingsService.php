<?php

declare(strict_types=1);

namespace App\Modules\Owner;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Repositories\AdminRepository;
use App\Services\AuditService;
use App\Services\Mail\MailerInterface;
use App\Services\SettingsService;

/**
 * Owner settings and module switches. Sensitive groups are Owner-only and
 * require password re-confirmation; every change is audited with secrets redacted.
 * Admins with settings.manage may change only the non-sensitive groups below.
 */
final class OwnerSettingsService
{
    public const ADMIN_EDITABLE_GROUPS = ['app', 'banners', 'privacy', 'avatars', 'rankings', 'tickets'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
        private readonly AdminRepository $admins,
        private readonly MailerInterface $mailer,
    ) {
    }

    public function all(AuthContext $a): array
    {
        $groups = $a->isOwner() ? $this->settings->groups() : self::ADMIN_EDITABLE_GROUPS;
        $out = [];
        foreach ($groups as $g) {
            $out[$g] = ['values' => $this->settings->group($g), 'sensitive' => in_array($g, SettingsService::SENSITIVE_GROUPS, true)];
        }
        return $out;
    }

    public function group(AuthContext $a, string $group): array
    {
        $this->assertAccess($a, $group);
        return ['group' => $group, 'values' => $this->settings->group($group), 'sensitive' => in_array($group, SettingsService::SENSITIVE_GROUPS, true)];
    }

    private function assertAccess(AuthContext $a, string $group): void
    {
        if (!in_array($group, $this->settings->groups(), true)) {
            throw ApiException::notFound('settings.group_invalid');
        }
        if (!$a->isOwner() && !($a->can('settings.manage') && in_array($group, self::ADMIN_EDITABLE_GROUPS, true))) {
            throw new ApiException('errors.owner_only', 403, [], [], 'owner_only');
        }
    }

    public function update(AuthContext $a, string $group, array $values, ?string $confirmPassword): array
    {
        $this->assertAccess($a, $group);
        $sensitive = in_array($group, SettingsService::SENSITIVE_GROUPS, true);
        if ($sensitive) {
            $owner = $this->admins->find($a->id);
            if ($confirmPassword === null || !password_verify($confirmPassword, $owner['password_hash'])) {
                throw new ApiException('errors.password_confirmation_failed', 422, [], ['confirm_password' => [__('errors.password_confirmation_failed')]], 'confirmation_required');
            }
        }
        $defaults = $this->settings->defaults()[$group];
        $clean = SettingsValidator::validate($group, $values, $defaults);
        // A masked secret echoed back by a client must not overwrite the stored secret.
        foreach ($clean as $k => $v) {
            if (in_array("$group.$k", SettingsService::SECRET_KEYS, true) && $v === '********') {
                unset($clean[$k]);
            }
        }
        $before = $this->settings->group($group);
        $this->settings->setGroup($group, $clean, $a->id);
        $after = $this->settings->group($group);
        $this->audit->log($group === 'modules' ? 'owner.modules_changed' : 'settings.updated', 'settings', $group, $before, $after, ['sensitive' => $sensitive]);
        return ['group' => $group, 'values' => $after];
    }

    public function testSmtp(AuthContext $a, string $to): void
    {
        try {
            $this->mailer->send($to, __('settings.smtp_test_ok'), __('settings.smtp_test_ok'));
        } catch (\Throwable) {
            $this->audit->log('settings.smtp_test_failed', 'settings', 'smtp');
            throw new ApiException('errors.mail_failed', 503, [], [], 'mail_failed');
        }
        $this->audit->log('settings.smtp_test_ok', 'settings', 'smtp');
    }
}
