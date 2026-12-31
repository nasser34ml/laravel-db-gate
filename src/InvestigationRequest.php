<?php

namespace ThirtyFourML\DbGate;

use ThirtyFourML\DbGate\Models\Investigation;

/** What your "db-gate.open" gate receives. It is asked when an investigation opens, and again on every call. */
final class InvestigationRequest
{
    public function __construct(
        public readonly string $profile,
        public readonly ?string $tenant,
        public readonly ?string $resource,
        public readonly ?string $key,
    ) {}

    public static function from(Investigation $investigation): self
    {
        return new self($investigation->profile, $investigation->tenant, $investigation->resource, $investigation->resource_key);
    }
}
