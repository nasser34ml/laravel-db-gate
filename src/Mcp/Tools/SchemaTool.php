<?php

namespace ThirtyFourML\DbGate\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class SchemaTool extends GateTool
{
    protected string $name = 'db_schema';

    protected string $operation = 'schema';

    protected string $description = 'Start here. Lists the resources you may read, the open investigation, the time zone and the current time.';

    protected function input(JsonSchema $schema): array
    {
        return [];
    }
}
