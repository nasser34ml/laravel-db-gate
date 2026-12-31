<?php

namespace ThirtyFourML\DbGate\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class DescribeTool extends GateTool
{
    protected string $name = 'db_describe';

    protected string $operation = 'describe';

    protected string $description = 'Lists the fields of one resource, how each is masked, what each allows, and its relations.';

    protected function input(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->required(),
        ];
    }
}
