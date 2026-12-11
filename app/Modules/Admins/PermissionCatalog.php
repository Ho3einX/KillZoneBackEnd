<?php

declare(strict_types=1);

namespace App\Modules\Admins;

/**
 * Granular permission catalog. Owner implicitly holds all permissions.
 * owner_only permissions can never be assigned to an Admin role.
 */
final class PermissionCatalog
{
    public const PERMISSIONS = [
        // code => [module, owner_only]
        'rooms.view' => ['rooms', false],
        'rooms.create' => ['rooms', false],
        'rooms.update' => ['rooms', false],
        'rooms.cancel' => ['rooms', false],
        'rooms.start' => ['rooms', false],
        'rooms.manage_participants' => ['rooms', false],
        'results.enter' => ['results', false],
        'results.publish' => ['results', false],
        'results.correct' => ['results', false],
        'settlements.finalize' => ['results', false],
        'deposits.review' => ['finance', false],
        'withdrawals.review' => ['finance', false],
        'withdrawals.process' => ['finance', false],
        'cards.review' => ['finance', false],
        'wallet.adjust' => ['finance', false],
        'finance.reports' => ['finance', false],
        'tickets.view' => ['tickets', false],
        'tickets.reply' => ['tickets', false],
        'tickets.close' => ['tickets', false],
        'users.view' => ['users', false],
        'users.restrict' => ['users', false],
        'users.status' => ['users', false],
        'scores.adjust' => ['rankings', false],
        'badges.manage' => ['badges', false],
        'badges.grant' => ['badges', false],
        'banners.manage' => ['content', false],
        'announcements.manage' => ['content', false],
        'app_releases.manage' => ['settings', false],
        'audit.view' => ['audit', false],
        'security.view' => ['audit', false],
        'settings.manage' => ['settings', false],
        'admins.manage' => ['admins', true],
    ];

    public const BUILTIN_ROLES = [
        'support-admin' => ['Support Admin', ['tickets.view', 'tickets.reply', 'tickets.close', 'users.view']],
        'room-admin' => ['Room Admin', ['rooms.view', 'rooms.create', 'rooms.update', 'rooms.cancel', 'rooms.start', 'rooms.manage_participants', 'results.enter', 'results.publish']],
        'financial-admin' => ['Financial Admin', ['deposits.review', 'withdrawals.review', 'withdrawals.process', 'cards.review', 'finance.reports', 'settlements.finalize', 'users.view']],
        'user-management-admin' => ['User Management Admin', ['users.view', 'users.restrict', 'users.status', 'badges.grant']],
    ];

    /** Capabilities that can be restricted per user (restriction catalog). */
    public const RESTRICTION_TYPES = [
        'join_rooms', 'enter_tournaments', 'create_teams', 'join_teams', 'send_messages',
        'request_withdrawals', 'submit_deposits', 'create_tickets',
    ];
}
