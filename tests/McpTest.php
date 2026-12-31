<?php

namespace ThirtyFourML\DbGate\Tests;

use Illuminate\Testing\TestResponse;
use ThirtyFourML\DbGate\Models\Call;

class McpTest extends TestCase
{
    public function test_tools_are_listed_as_read_only(): void
    {
        $tools = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        $this->assertEqualsCanonicalizing(['db_schema', 'db_describe', 'db_query', 'db_sql', 'db_validate', 'db_named', 'db_run_named'], $tools->keys()->all());
        $this->assertTrue($tools->every(fn (array $tool): bool => $tool['annotations']['readOnlyHint'] === true));
    }

    public function test_mcp_and_rest_give_the_same_answer_and_the_same_record(): void
    {
        $this->open();
        $query = ['resource' => 'orders', 'select' => ['status', 'email']];

        $mcp = json_decode($this->tool('db_query', $query)->json('result.content.0.text'), true);

        $this->assertSame($this->agent('POST', 'query', $query)->json('rows'), $mcp['rows']);
        $this->assertSame(['mcp', 'rest'], Call::query()->where('operation', 'query')->orderBy('id')->pluck('transport')->all());
    }

    public function test_refusals_reach_the_agent_as_tool_errors(): void
    {
        $response = $this->tool('db_schema')->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('no_investigation', $response->json('result.content.0.text'));

        $this->open('engineer');
        $this->assertStringContainsString('sql_refused', $this->tool('db_sql', ['sql' => 'DELETE FROM orders'])->json('result.content.0.text'));
        $this->assertStringContainsString('timeout', $this->tool('db_run_named', ['name' => 'failed_payments', 'input' => ['day' => '2026-12-30']])->json('result.content.0.text'));
    }

    public function test_mcp_needs_the_agent_token(): void
    {
        $this->postJson('/db-gate/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
    }

    /** @param  array<string, mixed>  $arguments */
    private function tool(string $name, array $arguments = []): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }

    /** @param  array<string, mixed>  $params */
    private function rpc(string $method, array $params = []): TestResponse
    {
        $this->app->forgetScopedInstances();

        return $this->withToken($this->token)->postJson('/db-gate/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }
}
