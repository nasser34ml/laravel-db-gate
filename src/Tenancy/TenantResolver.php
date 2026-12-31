<?php

namespace ThirtyFourML\DbGate\Tenancy;

interface TenantResolver
{
    /**
     * The connection config of the tenant's own database, before the reader's credentials are applied.
     * Must throw GateException for a tenant that does not exist.
     *
     * @return array<string, mixed>
     */
    public function connection(?string $tenant): array;

    /** @return iterable<int, string|null> every tenant, for the views and doctor commands */
    public function tenants(): iterable;
}
