<?php

namespace ThirtyFourML\DbGate\Tenancy;

use ThirtyFourML\DbGate\Exceptions\PolicyException;

/** One database. The tenant, if any, is only a value for resources that set tenant_column. */
class SingleDatabaseResolver implements TenantResolver
{
    public function connection(?string $tenant): array
    {
        $name = config('db-gate.database.connection') ?? config('database.default');

        return config("database.connections.{$name}")
            ?? throw new PolicyException("The database connection [{$name}] is not configured.");
    }

    public function tenants(): iterable
    {
        return [null];
    }
}
