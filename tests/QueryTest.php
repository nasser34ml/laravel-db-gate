<?php

namespace ThirtyFourML\DbGate\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ThirtyFourML\DbGate\Models\Investigation;

class QueryTest extends TestCase
{
    public function test_support_reads_only_its_own_record_with_masked_values(): void
    {
        $this->open();

        $response = $this->agent('POST', 'query', ['resource' => 'orders'])->assertOk()->assertJsonCount(1, 'rows');

        $response->assertJsonPath('rows.0.status', 'pending')
            ->assertJsonPath('rows.0.email', 'c***')
            ->assertJsonPath('rows.0.customer_name', '[hidden]')
            ->assertJsonMissingPath('rows.0.id')->assertJsonMissingPath('rows.0.password');
        $this->assertStringNotContainsString(self::EMAIL, $response->getContent());
    }

    public function test_an_agent_follows_a_record_through_its_relations(): void
    {
        $this->open();

        $order = $this->agent('POST', 'query', ['resource' => 'orders', 'include' => [['relation' => 'payments', 'select' => ['reason'], 'limit' => 5]]])
            ->assertOk()->assertJsonCount(2, 'rows.0.payments')->assertJsonPath('rows.0.payments.0.reason', 'card_declined');

        $this->agent('POST', 'query', ['from_ref' => $order->json('rows.0.payments.0.row_ref'), 'relation' => 'events'])
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.code', 'gateway_5xx');
    }

    public function test_support_cannot_leave_its_record(): void
    {
        $this->open();

        $this->agent('POST', 'query', ['resource' => 'payments'])->assertForbidden()->assertJsonPath('error', 'scope_denied');
        $ref = $this->agent('POST', 'query', ['resource' => 'orders'])->json('rows.0.row_ref');
        $payments = $this->agent('POST', 'query', ['from_ref' => $ref, 'relation' => 'payments', 'aggregate' => ['count' => true]]);
        $payments->assertJsonPath('rows.0.count', 2);

        // The row moves to another order: a handle issued earlier must stop working.
        $payment = $this->agent('POST', 'query', ['from_ref' => $ref, 'relation' => 'payments', 'limit' => 1])->json('rows.0.row_ref');
        DB::table('payments')->where('id', 11)->update(['order_id' => 2]);
        $this->agent('POST', 'query', ['from_ref' => $payment, 'relation' => 'events'])->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_a_row_ref_does_not_work_in_another_investigation(): void
    {
        $first = $this->open();
        $ref = $this->agent('POST', 'query', ['resource' => 'orders'])->json('rows.0.row_ref');
        $first->update(['revoked_at' => now()]);
        $this->open('support', '2');

        $this->agent('POST', 'query', ['from_ref' => $ref, 'relation' => 'payments'])->assertJsonPath('error', 'reference_unavailable');
    }

    public function test_engineer_filters_sorts_and_counts_across_the_tenant(): void
    {
        $this->open('engineer');

        $this->agent('POST', 'query', ['resource' => 'orders', 'select' => ['status'], 'order_by' => [['field' => 'total', 'direction' => 'desc']]])
            ->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.status', 'paid'); // the deleted order is not there
        $this->agent('POST', 'query', ['resource' => 'payments', 'filters' => [['field' => 'status', 'op' => '=', 'value' => 'failed']], 'aggregate' => ['count' => true, 'group_by' => ['reason']]])
            ->assertJsonPath('rows.0.reason', 'timeout')->assertJsonPath('rows.0.count', 2);
        // A number against a text column must not match every row.
        $this->agent('POST', 'query', ['resource' => 'orders', 'filters' => [['field' => 'status', 'op' => '=', 'value' => 0]]])->assertJsonCount(0, 'rows');
    }

    /** @param  array<string, mixed>  $query */
    #[DataProvider('refusedQueries')]
    public function test_it_refuses_queries_outside_the_policy(array $query, string $error): void
    {
        $this->open();

        $this->agent('POST', 'query', ['resource' => 'orders', ...$query])->assertStatus(422)->assertJsonPath('error', $error);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function refusedQueries(): array
    {
        return [
            'unlisted column' => [['select' => ['password']], 'field_unavailable'],
            'internal column' => [['select' => ['id']], 'field_unavailable'],
            'filter on a masked column' => [['filters' => [['field' => 'email', 'op' => '=', 'value' => 'c***']]], 'operation_unavailable'],
            'sort on a masked column' => [['order_by' => [['field' => 'email']]], 'operation_unavailable'],
            'group on a masked column' => [['aggregate' => ['count' => true, 'group_by' => ['customer_name']]], 'operation_unavailable'],
            'operator the field does not allow' => [['filters' => [['field' => 'status', 'op' => '>', 'value' => 'a']]], 'operation_unavailable'],
            'like' => [['filters' => [['field' => 'status', 'op' => 'like', 'value' => 'p%']]], 'invalid_request'],
            'sql in a field name' => [['select' => ['status` FROM users -- ']], 'field_unavailable'],
            'unknown key' => [['raw' => '1=1'], 'invalid_request'],
            'array as value' => [['filters' => [['field' => 'status', 'op' => '=', 'value' => ['a' => 'b']]]], 'invalid_request'],
            'unknown relation' => [['include' => [['relation' => 'users']]], 'relation_unavailable'],
        ];
    }

    public function test_limits_hold(): void
    {
        config(['db-gate.profiles.engineer.limits.rows' => 2, 'db-gate.profiles.engineer.limits.rows_total' => 3]);
        $this->open('engineer');

        $this->agent('POST', 'query', ['resource' => 'payments'])->assertJsonCount(2, 'rows')->assertJsonPath('truncated', true)->assertJsonPath('rows_left', 1);
        $this->agent('POST', 'query', ['resource' => 'payments'])->assertJsonCount(1, 'rows');
        $this->agent('POST', 'query', ['resource' => 'payments'])->assertStatus(429)->assertJsonPath('error', 'limit_exceeded');
    }

    public function test_sensitive_text_in_a_clear_field_is_suppressed(): void
    {
        DB::table('orders')->where('id', 1)->update(['note' => 'write to '.self::EMAIL]);
        $this->open();

        $this->agent('POST', 'query', ['resource' => 'orders', 'select' => ['note']])->assertJsonPath('rows.0.note', '[suppressed: email]');
    }

    public function test_schema_and_describe_show_only_published_names(): void
    {
        $this->open();

        $this->agent('GET', 'schema')->assertOk()->assertJsonPath('timezone', 'Africa/Cairo')->assertJsonPath('sql_allowed', false)
            ->assertJsonPath('investigation.starts_from', 'orders');
        $orders = $this->agent('GET', 'schema/orders')->assertOk();
        $this->assertSame(['status', 'total', 'created_at', 'email', 'customer_name', 'note'], array_column($orders->json('fields'), 'name'));
        $this->assertSame('decimal', $orders->json('fields.1.type'));
        config(['db-gate.resources.orders.fields.status.values' => [0 => 'New', 1 => 'Paid']]);
        $this->app->forgetScopedInstances();
        Artisan::call('db-gate:views', ['--apply' => true]);
        Investigation::query()->update(['revoked_at' => now()]);
        $this->open();
        $this->assertStringContainsString('"values":{"0":"New","1":"Paid"}', $this->agent('GET', 'schema/orders')->getContent());
        $this->agent('GET', 'schema/users')->assertStatus(422)->assertJsonPath('error', 'resource_unavailable');
    }

    public function test_named_investigation_uses_the_calendar_day_of_the_stored_times(): void
    {
        $this->open('engineer');

        $this->agent('GET', 'investigations')->assertJsonPath('investigations.0.name', 'failed_payments');
        $this->agent('POST', 'investigations/failed_payments/run', ['day' => '2026-12-30'])->assertOk()
            ->assertJsonPath('rows', [['reason' => 'timeout', 'total' => 2], ['reason' => 'card_declined', 'total' => 1]]);
        $this->agent('POST', 'investigations/failed_payments/run', ['day' => 'x'])->assertStatus(422);
    }

    public function test_named_investigations_respect_the_profile(): void
    {
        $this->open();

        $this->agent('GET', 'investigations')->assertJsonPath('investigations', []);
        $this->agent('POST', 'investigations/failed_payments/run', ['day' => '2026-12-30'])->assertJsonPath('error', 'investigation_unavailable');
    }
}
