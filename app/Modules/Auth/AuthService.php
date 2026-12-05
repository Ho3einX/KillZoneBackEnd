<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Modules\Sessions\TokenService;
use App\Modules\Users\UserPresenter;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Uuid;

/** Player authentication: email OTP only (no usernames/passwords). */
final class AuthService
{
    public function __construct(
        private readonly Database $db,
        private readonly OtpService $otp,
        private readonly TokenService $tokens,
        private readonly UserRepository $users,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
    ) {
    }

    public function requestOtp(string $email): void
    {
        $this->otp->send($email);
    }

    public function verifyOtp(string $email, string $code, array $device): array
    {
        $this->otp->verify($email, $code);
        $user = $this->users->findByEmail($email);
        if ($user) {
            $this->tokens->assertAccountUsable('user', $user);
            $pair = $this->tokens->createSession('user', (int) $user['id'], $device);
            $this->audit->log('auth.user_login', 'user', $user['id'], null, null, ['session_id' => $pair['session_id']], 'user', (int) $user['id']);
            return [
                'status' => 'authenticated',
                'tokens' => $pair,
                'user' => UserPresenter::private($user, $this->settings->get('privacy.defaults', [])),
            ];
        }
        return ['status' => 'registration_required'] + $this->tokens->issueRegistrationToken($email);
    }

    public function completeRegistration(string $registrationToken, array $profile, array $device): array
    {
        [$email, $jti] = $this->tokens->verifyRegistrationToken($registrationToken);
        $avatars = (array) $this->settings->get('avatars.allowed', []);
        $avatar = $avatars ? $avatars[random_int(0, count($avatars) - 1)] : 'avatar_01';

        $userId = $this->db->transaction(function () use ($email, $jti, $profile, $avatar) {
            $used = $this->db->run(
                'UPDATE registration_tokens SET used_at = ? WHERE jti = ? AND email = ? AND used_at IS NULL AND expires_at > ?',
                [Clock::db(), $jti, $email, Clock::db()]
            )->rowCount();
            if ($used !== 1) {
                throw new ApiException('auth.registration_token_invalid', 401, [], [], 'registration_token_invalid');
            }
            if ($this->users->findByEmail($email)) {
                throw ApiException::conflict('auth.email_taken');
            }
            if ($this->users->codmUidTaken($profile['codm_uid'])) {
                throw new \App\Core\ValidationException(['codm_uid' => [__('auth.codm_uid_taken')]]);
            }
            $now = Clock::db();
            try {
                return $this->users->create([
                    'public_id' => Uuid::v4(),
                    'email' => $email,
                    'codm_uid' => $profile['codm_uid'],
                    'codm_username' => $profile['codm_username'],
                    'phone' => $profile['phone'],
                    'display_name' => $profile['display_name'],
                    'avatar' => $avatar,
                    'status' => 'active',
                    'score' => 0,
                    'score_achieved_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\PDOException $e) {
                if (\App\Core\Database::isDuplicateKey($e)) {
                    throw ApiException::conflict('auth.email_taken');
                }
                throw $e;
            }
        });
        $this->audit->log('auth.user_registered', 'user', $userId, null, ['email_domain' => 'gmail.com'], [], 'user', $userId);
        $pair = $this->tokens->createSession('user', $userId, $device);
        return [
            'status' => 'authenticated',
            'tokens' => $pair,
            'user' => UserPresenter::private($this->users->find($userId), $this->settings->get('privacy.defaults', [])),
        ];
    }
}
