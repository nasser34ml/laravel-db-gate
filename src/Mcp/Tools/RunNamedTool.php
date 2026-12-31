<?php

namespace ThirtyFourML\DbGate\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class RunNamedTool extends GateTool
{
    protected string $name = 'db_run_named';

    protected string $operation = 'run';

    protected string $description = 'Runs a ready-made investigation from db_named.';

    protected function input(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'input' => $schema->object(),
        ];
    }
}
