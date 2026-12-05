<?php

declare(strict_types=1);

namespace App\Core;

/** Per-request ambient data used by services (audit, security logging). */
final class RequestContext
{
    public string $requestId = '';
    public string $ip = '0.0.0.0';
    public string $userAgent = '';
    public string $endpoint = '';
    public ?AuthContext $auth = null;
    public ?string $deviceId = null;

    public function reset(): void
    {
        $this->requestId = '';
        $this->ip = '0.0.0.0';
        $this->userAgent = '';
        $this->endpoint = '';
        $this->auth = null;
        $this->deviceId = null;
    }

    public function actorType(): string
    {
        return $this->auth?->type ?? 'system';
    }

    public function actorId(): ?int
    {
        return $this->auth?->id;
    }
}
