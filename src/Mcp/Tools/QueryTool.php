<?php

namespace ThirtyFourML\DbGate\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class QueryTool extends GateTool
{
    protected string $name = 'db_query';

    protected string $operation = 'query';

    protected string $description = 'Reads masked rows with a structured query. Each row has a row_ref you can follow with from_ref and relation.';

    protected function input(JsonSchema $schema): array
    {
        return $this->structuredQuery($schema);
    }
}
