<?php

namespace ThirtyFourML\DbGate\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Gateway;
use ThirtyFourML\DbGate\Identity;

abstract class GateTool extends Tool
{
    protected string $operation;

    /** @return array<string, mixed> */
    abstract protected function input(JsonSchema $schema): array;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->input($schema),
            'investigation_id' => $schema->string()->description('Only needed when several investigations are open.'),
        ];
    }

    public function handle(Request $request, Gateway $gateway): Response
    {
        $input = $request->all();
        $id = $input['investigation_id'] ?? null;
        unset($input['investigation_id']);

        try {
            $identity = request()->attributes->get('db-gate.identity');
            if (! $identity instanceof Identity) {
                throw new GateException('unauthenticated', 'This server works over HTTP with an agent token.', 401);
            }

            return Response::json($gateway->handle($this->operation, $input, $identity->withInvestigation(is_string($id) ? $id : null), 'mcp'));
        } catch (GateException $e) {
            return Response::error(json_encode(['error' => $e->reason, 'hint' => $e->getMessage()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
    }

    /** @return array<string, mixed> */
    protected function structuredQuery(JsonSchema $schema): array
    {
        return [
            'resource' => $schema->string()->description('Resource to read. Leave out when you use from_ref.'),
            'from_ref' => $schema->string()->description('row_ref of a record you already read. Needs relation.'),
            'relation' => $schema->string()->description('Relation to follow from from_ref.'),
            'select' => $schema->array()->items($schema->string())->description('Field names. Default: all.'),
            'filters' => $schema->array()->items($schema->object([
                'field' => $schema->string()->required(),
                'op' => $schema->string()->enum(['=', '!=', 'in', 'null', 'not_null', '<', '<=', '>', '>=', 'between'])->required(),
                'value' => $schema->union(['string', 'number', 'boolean', 'array'])->description('A list for in and between. Leave out for null and not_null.'),
            ])),
            'order_by' => $schema->array()->items($schema->object([
                'field' => $schema->string()->required(),
                'direction' => $schema->string()->enum(['asc', 'desc']),
            ])),
            'include' => $schema->array()->items($schema->object([
                'relation' => $schema->string()->required(),
                'select' => $schema->array()->items($schema->string()),
                'limit' => $schema->integer(),
            ]))->description('Related records to return inside each row.'),
            'aggregate' => $schema->object([
                'count' => $schema->boolean()->required(),
                'group_by' => $schema->array()->items($schema->string()),
            ])->description('Count rows, optionally per group.'),
            'limit' => $schema->integer(),
        ];
    }
}
