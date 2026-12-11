<?php

// Endpoint documentation source (rendered into api.md and docs/openapi.json by bin/gen-docs.php).
// Keys: group, summary, body/query (field => rule & meaning), msg (Persian catalog key), status, data (example), errors, notes.

$tokens = ['access_token' => 'eyJhbGciOiJIUzI1NiIs...', 'token_type' => 'Bearer', 'expires_in' => 900, 'access_expires_at' => '2026-12-06T10:15:00Z', 'refresh_token' => '6f1c...e2.Zk3...', 'session_id' => '6f1c9a52-8b1e-4c55-9a0e-3c2f1d0b7e21'];
$user = ['id' => '9d6f3a1e-2b4c-4d8e-9f00-1a2b3c4d5e6f', 'email' => 'player@gmail.com', 'codm_uid' => '6789012345', 'codm_username' => 'Ghost', 'phone' => '09123456789', 'display_name' => 'گوست', 'avatar' => 'avatar_03', 'avatar_frame' => 'bronze', 'avatar_frame_choice' => 'auto', 'status' => 'active', 'status_label' => 'فعال', 'score' => 120, 'privacy' => ['show_codm_uid' => false, 'show_rank' => true, 'show_score' => true, 'show_badges' => true, 'show_matches' => true, 'show_join_date' => true], 'bank_card' => null, 'joined_at' => '2026-12-01T08:00:00Z'];
$device = ['device_name' => 'optional string ≤100 (e.g. "Pixel 8")', 'os' => 'optional string ≤30 (android)', 'os_version' => 'optional string ≤30 (Android version)', 'app_version' => 'optional string ≤30'];

return [
    'GET /api/v1/system/health' => ['group' => 'System', 'summary' => 'Liveness probe.', 'msg' => 'common.health', 'data' => ['status' => 'ok', 'time' => '2026-12-06T10:00:00Z']],
    'GET /api/v1/system/info' => ['group' => 'System', 'summary' => 'Public, non-sensitive app information (name, modules, maintenance flag, approved avatar set, server time).', 'msg' => 'common.fetched',
        'data' => ['name' => 'KILLZONE', 'display_timezone' => 'Asia/Tehran', 'currency' => 'toman', 'maintenance' => false, 'modules' => ['rooms' => true, 'teams' => true], 'avatars' => ['avatar_01', 'avatar_02'], 'avatar_frames' => [['key' => 'bronze', 'name' => 'قاب برنزی', 'animated' => false, 'unlock_tier' => 2], ['key' => 'gold_blaze', 'name' => 'خورشید طلایی', 'animated' => true, 'unlock_tier' => 4]], 'server_time' => '2026-12-06T10:00:00Z']],

    // ---------------- Authentication ----------------
    'POST /api/v1/auth/otp/request' => ['group' => 'Authentication', 'summary' => 'Send a six-digit email OTP (registration and login). The response is identical whether or not the email is registered.',
        'body' => ['email' => 'required; exact domain gmail.com (lower-cased; googlemail.com, gmail.co, sub-domains and lookalikes rejected); ≤254'],
        'msg' => 'auth.otp_sent', 'data' => ['resend_hint_seconds' => 60],
        'errors' => ['422 validation_failed errors.validation — email is not an exact @gmail.com address', '429 otp_cooldown auth.otp_cooldown — progressive resend cooldown; `Retry-After` header', '429 otp_email_limit auth.otp_cooldown — max sends per email per window', '429 otp_ip_limit errors.too_many_requests — max sends per IP per window', '429 otp_global_limit errors.too_many_requests — global cap', '503 mail_failed errors.mail_failed — SMTP failure (same response for every address)'],
        'notes' => 'OTP: CSPRNG, stored only as an HMAC, valid 5 minutes, single use, 5 wrong attempts max. Requesting a new code invalidates older codes.'],
    'POST /api/v1/auth/otp/verify' => ['group' => 'Authentication', 'summary' => 'Verify the OTP. Existing account → a new device session (tokens). New email → a short-lived registration token that can only complete profile creation.',
        'body' => ['email' => 'required; exact gmail.com', 'code' => 'required; exactly 6 digits (Persian digits accepted)'] + $device,
        'msg' => 'auth.login_success', 'alt_msgs' => ['auth.registration_required'], 'data' => ['status' => 'authenticated', 'tokens' => $tokens, 'user' => $user],
        'errors' => ['422 otp_invalid auth.otp_invalid — wrong/expired/consumed code (generic)', '422 otp_locked auth.otp_locked — 5 wrong attempts; request a new code', '403 account_banned errors.account_banned'],
        'notes' => 'New user variant (message `auth.registration_required`): `{"status":"registration_required","registration_token":"…","expires_at":"…"}`.'],
    'POST /api/v1/auth/register' => ['group' => 'Authentication', 'summary' => 'Complete profile creation with the registration token. A random avatar from the approved set is assigned.', 'status' => 201,
        'body' => ['registration_token' => 'required; from otp/verify (single use, 15 min)', 'codm_uid' => 'required; 5–20 digits; unique', 'codm_username' => 'required; 2–32 chars', 'phone' => 'required; Iranian mobile, normalized to 09XXXXXXXXX', 'display_name' => 'required; 2–32 chars'] + $device,
        'msg' => 'auth.registration_complete', 'data' => ['status' => 'authenticated', 'tokens' => $tokens, 'user' => $user],
        'errors' => ['401 registration_token_invalid auth.registration_token_invalid — expired, reused or tampered', '409 conflict auth.email_taken', '422 validation_failed errors.validation — e.g. codm_uid already registered']],
    'POST /api/v1/auth/refresh' => ['group' => 'Authentication', 'summary' => 'Rotate the refresh token (users). The old refresh token is revoked; presenting it again revokes the whole session and records a security event.',
        'body' => ['refresh_token' => 'required string ≤200'], 'msg' => 'auth.refreshed', 'data' => ['tokens' => $tokens],
        'errors' => ['401 refresh_invalid auth.refresh_invalid — unknown/expired/revoked', '401 refresh_token_reused auth.refresh_reused — reuse detected, whole session revoked + security event']],
    'POST /api/v1/auth/logout' => ['group' => 'Authentication', 'summary' => 'Log out the current device (always allowed). Revocation is effective immediately.', 'msg' => 'auth.logged_out'],
    'POST /api/v1/auth/logout-all' => ['group' => 'Authentication', 'summary' => 'Terminate ALL sessions including the current one. Because it terminates other sessions, the current session must be ≥ 5 full days old (Owner exempt).', 'msg' => 'auth.logged_out_all', 'data' => ['revoked' => 3],
        'errors' => ['403 session_too_young sessions.too_young — current session younger than sessions.min_age_days_to_revoke_others (default 5 full days)']],
    'POST /api/v1/admin/auth/login' => ['group' => 'Admin/Owner', 'summary' => 'Admin/Owner username + password login (no OTP). Progressive lockout per username+IP, username+device (X-Device-Id) and a higher username-wide threshold.',
        'body' => ['username' => 'required ≤64', 'password' => 'required ≤200'] + $device, 'msg' => 'auth.login_success',
        'data' => ['tokens' => $tokens, 'account' => ['id' => 'b1c2…', 'username' => 'adm_k3h8p2qa', 'type' => 'admin', 'must_change_password' => false, 'permissions' => ['rooms.view', 'rooms.create']]],
        'errors' => ['401 invalid_credentials auth.admin_login_failed — generic for unknown user / wrong password / disabled account', '429 admin_locked auth.admin_locked — temporary lockout (exponential, capped); `Retry-After` header'],
        'notes' => 'When `must_change_password` is true every admin endpoint except change-password and logout returns 403 `must_change_password`.'],
    'POST /api/v1/admin/auth/refresh' => ['group' => 'Admin/Owner', 'summary' => 'Rotate an admin/owner refresh token (same semantics as /auth/refresh).', 'body' => ['refresh_token' => 'required'], 'msg' => 'auth.refreshed', 'data' => ['tokens' => $tokens]],
    'POST /api/v1/admin/auth/logout' => ['group' => 'Admin/Owner', 'summary' => 'Log out the current admin device.', 'msg' => 'auth.logged_out'],
    'POST /api/v1/admin/auth/logout-all' => ['group' => 'Admin/Owner', 'summary' => 'Terminate all own sessions (5-day rule; Owner exempt).', 'msg' => 'auth.logged_out_all', 'data' => ['revoked' => 2]],
    'POST /api/v1/admin/auth/change-password' => ['group' => 'Admin/Owner', 'summary' => 'Change own password with the current password. Always allowed for a forced change; otherwise only if `admin_security.allow_self_password_change` is on. Other sessions are revoked.',
        'body' => ['current_password' => 'required', 'new_password' => 'required; ≥12 chars with letters and digits; different from current'], 'msg' => 'auth.password_changed',
        'errors' => ['422 validation_failed errors.validation — wrong current password / weak or reused password', '403 forbidden auth.password_change_disabled']],
    'POST /api/v1/admin/auth/forgot-password' => ['group' => 'Admin/Owner', 'summary' => 'Documented stub: there is NO admin password recovery (no email/OTP reset). Always 404 with a Persian explanation; the Owner issues temporary passwords.', 'status' => 404, 'msg' => 'auth.no_password_recovery', 'success' => false],

    // ---------------- Profile ----------------
    'GET /api/v1/me' => ['group' => 'Profile', 'summary' => 'Current user private profile (email, phone, masked bank card, privacy settings).', 'msg' => 'users.profile', 'data' => $user],
    'PATCH /api/v1/me' => ['group' => 'Profile', 'summary' => 'Update allowed profile fields. Any other field (email, codm_uid, score, status, …) is rejected (mass-assignment protection).',
        'body' => ['codm_username' => 'optional 2–32', 'phone' => 'optional Iranian mobile', 'display_name' => 'optional 2–32'], 'msg' => 'users.profile_updated', 'data' => $user,
        'errors' => ['422 validation_failed errors.validation — unknown field (e.g. `score`) or invalid value']],
    'PUT /api/v1/me/privacy' => ['group' => 'Profile', 'summary' => 'Set public-profile visibility flags (filtered server-side).',
        'body' => ['show_codm_uid' => 'optional bool', 'show_rank' => 'optional bool', 'show_score' => 'optional bool', 'show_badges' => 'optional bool', 'show_matches' => 'optional bool', 'show_join_date' => 'optional bool'],
        'msg' => 'users.privacy_updated', 'data' => $user['privacy']],
    'PUT /api/v1/me/avatar' => ['group' => 'Profile', 'summary' => 'Select an avatar from the Owner-approved set.', 'body' => ['avatar' => 'required; one of settings avatars.allowed'], 'msg' => 'users.avatar_updated', 'data' => $user, 'errors' => ['422 validation_failed errors.validation — not an approved avatar']],
    'GET /api/v1/me/frames' => ['group' => 'Profile', 'summary' => 'Avatar frame catalog with my unlock state. Frames unlock by rank tier position (unlock_tier.order, 1 = lowest tier); with the default tiers Wooden unlocks 0 frames, Bronze 1, Silver 2, Gold 4, Legend 6. choice is auto (best frame my rank unlocks), none, or a frame key; current is the frame everyone sees (null = no frame). Clients ship each frame as <key>.webp.', 'msg' => 'common.fetched',
        'data' => ['choice' => 'auto', 'current' => 'gold_blaze', 'tier' => ['order' => 4, 'name' => 'طلا', 'min_score' => 800], 'unlocked_count' => 4, 'items' => [
            ['key' => 'bronze', 'name' => 'قاب برنزی', 'animated' => false, 'unlocked' => true, 'unlock_tier' => ['order' => 2, 'name' => 'برنز', 'min_score' => 100]],
            ['key' => 'legend_aurora', 'name' => 'شفق نئونی', 'animated' => true, 'unlocked' => false, 'unlock_tier' => ['order' => 5, 'name' => 'افسانه', 'min_score' => 1400]],
        ]]],
    'PUT /api/v1/me/frame' => ['group' => 'Profile', 'summary' => 'Choose my avatar frame: a frame key my rank unlocks, auto, or none. A chosen frame above my current tier is hidden (the automatic pick shows) until I climb back. Every user reference (avatar_frame) shows the result to other players.', 'body' => ['frame' => 'required; auto | none | a key from GET /me/frames'], 'msg' => 'users.frame_updated',
        'data' => ['choice' => 'auto', 'current' => 'gold_blaze', 'tier' => ['order' => 4, 'name' => 'طلا', 'min_score' => 800], 'unlocked_count' => 4, 'items' => [
            ['key' => 'bronze', 'name' => 'قاب برنزی', 'animated' => false, 'unlocked' => true, 'unlock_tier' => ['order' => 2, 'name' => 'برنز', 'min_score' => 100]],
            ['key' => 'legend_aurora', 'name' => 'شفق نئونی', 'animated' => true, 'unlocked' => false, 'unlock_tier' => ['order' => 5, 'name' => 'افسانه', 'min_score' => 1400]],
        ]],
        'errors' => ['422 validation_failed errors.validation — unknown frame', '422 frame_locked users.frame_locked — my rank has not unlocked it']],
    'GET /api/v1/me/restrictions' => ['group' => 'Profile', 'summary' => 'Active capability restrictions on my account.', 'msg' => 'common.list',
        'data' => ['items' => [['id' => 4, 'type' => 'join_rooms', 'type_label' => 'ورود به اتاق‌ها', 'reason' => 'رفتار نامناسب', 'status' => 'active', 'status_label' => 'فعال', 'starts_at' => '2026-12-01T00:00:00Z', 'ends_at' => '2026-12-08T00:00:00Z']]]],
    'GET /api/v1/users/{id}/profile' => ['group' => 'Profile', 'summary' => 'Public profile by user public id. Privacy flags remove fields entirely; email, phone, bank details, IPs, sessions and security data are never included.', 'msg' => 'users.public_profile',
        'data' => ['id' => '9d6f…', 'display_name' => 'گوست', 'avatar' => 'avatar_03', 'avatar_frame' => 'silver', 'codm_username' => 'Ghost', 'score' => 450, 'joined_at' => '2026-12-01T08:00:00Z', 'rank' => ['id' => 3, 'name' => 'نقره', 'min_score' => 400, 'max_score' => 800], 'badges' => [['id' => 'a1…', 'name' => 'Champion']], 'matches' => ['completed_matches' => 12, 'recent' => []]],
        'errors' => ['404 not_found errors.not_found — unknown or banned user']],

    // ---------------- Sessions ----------------
    'GET /api/v1/sessions' => ['group' => 'Sessions', 'summary' => 'List my active device sessions (users, admins, owner).', 'msg' => 'sessions.list',
        'data' => ['items' => [['id' => '6f1c…', 'current' => true, 'device_name' => 'Pixel 8', 'os' => 'android', 'os_version' => '14', 'app_version' => '1.0.0', 'ip' => '203.0.113.10', 'last_ip' => '203.0.113.10', 'login_at' => '2026-12-01T08:00:00Z', 'last_active_at' => '2026-12-06T09:59:00Z']], 'can_revoke_others' => false, 'can_revoke_others_at' => '2026-12-06T08:00:00Z']],
    'DELETE /api/v1/sessions/{id}' => ['group' => 'Sessions', 'summary' => 'Terminate one of my OTHER sessions. Requires the current session to be ≥ 5 full days old (Owner exempt).', 'msg' => 'sessions.revoked',
        'errors' => ['403 session_too_young sessions.too_young', '404 not_found errors.not_found — not my session (IDOR-safe)', '422 unprocessable sessions.use_logout']],
    'POST /api/v1/sessions/revoke-others' => ['group' => 'Sessions', 'summary' => 'Terminate all my other sessions (5-day rule; Owner exempt).', 'msg' => 'sessions.revoked_others', 'data' => ['revoked' => 2], 'errors' => ['403 session_too_young sessions.too_young']],
    'PUT /api/v1/sessions/current/push-token' => ['group' => 'Sessions', 'summary' => 'Register/clear the FCM device token for the current session (used only if Owner enabled push).', 'body' => ['push_token' => 'nullable string ≤512'], 'msg' => 'sessions.push_token_saved'],
    'GET /api/v1/admin/sessions' => ['group' => 'Sessions', 'summary' => 'Admin alias of GET /sessions.', 'msg' => 'sessions.list'],
    'DELETE /api/v1/admin/sessions/{id}' => ['group' => 'Sessions', 'summary' => 'Admin alias of DELETE /sessions/{id} (5-day rule; Owner exempt).', 'msg' => 'sessions.revoked'],
    'POST /api/v1/admin/sessions/revoke-others' => ['group' => 'Sessions', 'summary' => 'Admin alias of POST /sessions/revoke-others.', 'msg' => 'sessions.revoked_others', 'data' => ['revoked' => 1]],
    'PUT /api/v1/admin/sessions/current/push-token' => ['group' => 'Sessions', 'summary' => 'Admin alias of push-token registration.', 'body' => ['push_token' => 'nullable string ≤512'], 'msg' => 'sessions.push_token_saved'],
    'GET /api/v1/owner/sessions' => ['group' => 'Sessions', 'summary' => 'Owner: list sessions of any user/admin.', 'query' => ['account_type' => 'required user|admin', 'account_id' => 'required public id (uuid)', 'include_revoked' => 'optional bool'], 'msg' => 'sessions.list', 'data' => ['items' => []]],
    'DELETE /api/v1/owner/sessions/{id}' => ['group' => 'Sessions', 'summary' => 'Owner: terminate any session immediately (no 5-day restriction). Audited.', 'msg' => 'sessions.revoked'],
    'POST /api/v1/owner/sessions/revoke-account' => ['group' => 'Sessions', 'summary' => 'Owner: terminate all sessions of a user or admin immediately.', 'body' => ['account_type' => 'required user|admin', 'account_id' => 'required uuid'], 'msg' => 'sessions.revoked_others', 'data' => ['revoked' => 4]],
];
