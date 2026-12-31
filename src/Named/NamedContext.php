<?php

namespace ThirtyFourML\DbGate\Named;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use ThirtyFourML\DbGate\Models\Investigation;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Query\QueryEngine;

final class NamedContext
{
    public function __construct(
        private readonly Connection $connection,
        public readonly Investigation $investigation,
        private readonly QueryEngine $engine,
        private readonly Policy $policy,
    ) {}

    /** The masked view of a resource, already limited to the tenant and, for record scope, to the starting record. */
    public function query(string $resource): Builder
    {
        return $this->engine->scoped($this->connection, $this->investigation, $resource);
    }

    /** The view's name, for joins. A joined view is NOT limited to the starting record: join it on the scoped one. */
    public function view(string $resource): string
    {
        return $this->policy->resource($this->investigation->profile, $resource)->view;
    }
}
