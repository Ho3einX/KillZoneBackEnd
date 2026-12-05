<?php

declare(strict_types=1);

namespace App\Core;

/** The authenticated principal of a request. */
final class AuthContext
{
    public function __construct(
        public readonly string $type,          // user | admin | owner
        public readonly int $id,
        public readonly string $sessionId,
        public readonly array $account,
        public readonly array $permissions = [],
        public readonly string $sessionCreatedAt = '',
    ) {
    }

    public function isUser(): bool
    {
        return $this->type === 'user';
    }

    public function isOwner(): bool
    {
        return $this->type === 'owner';
    }

    public function isStaff(): bool
    {
        return $this->type === 'admin' || $this->type === 'owner';
    }

    /** Owner implicitly holds every permission. */
    public function can(string $permission): bool
    {
        return $this->type === 'owner' || ($this->type === 'admin' && in_array($permission, $this->permissions, true));
    }

    /** account_type used in sessions / audit tables. */
    public function accountType(): string
    {
        return $this->type === 'user' ? 'user' : 'admin';
    }
}
