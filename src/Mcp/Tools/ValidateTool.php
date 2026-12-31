<?php

namespace ThirtyFourML\DbGate\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class ValidateTool extends GateTool
{
    protected string $name = 'db_validate';

    protected string $operation = 'validate';

    protected string $description = 'Checks a structured query or an SQL statement without reading any rows.';

    protected function input(JsonSchema $schema): array
    {
        return [
            'sql' => $schema->string(),
            'bindings' => $schema->array(),
            ...$this->structuredQuery($schema),
        ];
    }
}
