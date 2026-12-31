<?php

namespace ThirtyFourML\DbGate;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\PersonalAccessToken;

/** Who is calling: the agent's token, the person who owns it, and where the call came from. */
final class Identity
{
    public function __construct(
        public readonly PersonalAccessToken $token,
        public readonly Authenticatable $owner,
        public readonly ?string $ip = null,
        public readonly ?string $userAgent = null,
        public readonly ?string $investigationId = null,
    ) {}

    public function withInvestigation(?string $id): self
    {
        return $id === null ? $this : new self($this->token, $this->owner, $this->ip, $this->userAgent, $id);
    }
}
