<?php

namespace ThirtyFourML\DbGate\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class NamedTool extends GateTool
{
    protected string $name = 'db_named';

    protected string $operation = 'investigations';

    protected string $description = 'Lists ready-made investigations: reviewed questions with a fixed query.';

    protected function input(JsonSchema $schema): array
    {
        return [];
    }
}
