<?php

namespace ThirtyFourML\DbGate\Tenancy;

use Illuminate\Database\Eloquent\Model;
use ThirtyFourML\DbGate\Exceptions\GateException;

/** stancl/tenancy with one database per tenant. It never switches the app into the tenant, so nothing can leak between requests. */
class StanclTenantResolver implements TenantResolver
{
    public function connection(?string $tenant): array
    {
        $found = $tenant === null ? null : $this->model()::query()->find($tenant);

        if ($found === null || (string) $found->getTenantKey() !== $tenant) {
            throw new GateException('unknown_tenant', 'This tenant does not exist.', 403);
        }

        return $found->database()->connection();
    }

    public function tenants(): iterable
    {
        foreach ($this->model()::query()->cursor() as $tenant) {
            yield (string) $tenant->getTenantKey();
        }
    }

    /** @return class-string<Model> */
    private function model(): string
    {
        return config('tenancy.tenant_model');
    }
}
