<?php

namespace ThirtyFourML\DbGate\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class SqlTool extends GateTool
{
    protected string $name = 'db_sql';

    protected string $operation = 'sql';

    protected string $description = 'Runs one SELECT on the masked views. Only for investigations where db_schema says sql_allowed. Use the sql_name of each resource.';

    protected function input(JsonSchema $schema): array
    {
        return [
            'sql' => $schema->string()->description('One SELECT or WITH statement. Single quotes for text, no comments, ? for bindings.')->required(),
            'bindings' => $schema->array()->description('One value for each ?.'),
        ];
    }
}
