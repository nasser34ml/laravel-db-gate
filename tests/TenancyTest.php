<?php

namespace ThirtyFourML\DbGate\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Exceptions\PolicyException;
use ThirtyFourML\DbGate\InvestigationRequest;
use ThirtyFourML\DbGate\Investigations;
use ThirtyFourML\DbGate\Models\Investigation;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Tenancy\StanclTenantResolver;

class TenancyTest extends TestCase
{
    public function test_each_stancl_tenant_reads_its_own_database(): void
    {
        $this->useTwoTenants();

        foreach (['a' => 'pending', 'b' => 'other-tenant'] as $tenant => $status) {
            $investigation = $this->openTenant('support', $tenant);
            $this->withHeader('X-DbGate-Investigation', $investigation->id)->agent('POST', 'query', ['resource' => 'orders'])
                ->assertOk()->assertJsonPath('rows.0.status', $status);
        }
        $this->assertSame('db_gate_test', DB::connection()->getDatabaseName());
    }

    public function test_sql_of_one_tenant_cannot_name_another_database(): void
    {
        $this->useTwoTenants();
        $this->openTenant('engineer', 'a');

        $this->sql('SELECT status FROM db_gate_test_other.dbg_engineer_orders')->assertStatus(422)->assertJsonPath('error', 'sql_refused');
        $this->sql('SELECT status FROM dbg_engineer_orders')->assertOk()->assertJsonMissing(['status' => 'other-tenant']);
    }

    public function test_a_tenant_without_a_database_does_not_stop_the_others(): void
    {
        $this->useTwoTenants();
        DB::table('tenants')->insert(['id' => 'gone', 'connection' => 'gone']);
        config(['database.connections.gone' => ['database' => 'db_gate_test_gone'] + config('database.connections.mysql')]);

        $this->assertSame(0, Artisan::call('db-gate:views', ['--apply' => true, '--grant' => true]));
        $this->assertStringContainsString('gone: skipped', Artisan::output());
        $this->assertSame(0, Artisan::call('db-gate:doctor'), Artisan::output());
    }

    public function test_an_unknown_tenant_is_refused(): void
    {
        $this->useTwoTenants();
        $this->expectException(GateException::class);

        $this->openTenant('engineer', 'a ');
    }

    public function test_a_shared_table_is_limited_to_the_tenant_of_the_investigation(): void
    {
        Schema::table('payments', fn ($table) => $table->unsignedInteger('company_id')->default(7));
        DB::table('payments')->where('id', 12)->update(['company_id' => 8]);
        config(['db-gate.resources.payments.tenant_column' => 'company_id', 'db-gate.resources.payments.profiles' => ['support']]);
        $this->app->forgetScopedInstances();
        Artisan::call('db-gate:views', ['--apply' => true, '--grant' => true]);
        $this->openTenant('support', '7');

        $response = $this->agent('POST', 'query', ['resource' => 'orders', 'include' => [['relation' => 'payments']]]);
        $response->assertOk()->assertJsonCount(1, 'rows.0.payments')->assertJsonMissingPath('rows.0.payments.0.gate_tenant');
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('unsafeConfigs')]
    public function test_an_unsafe_config_is_rejected(array $change): void
    {
        config($change);
        $this->expectException(PolicyException::class);

        $policy = new Policy(config('db-gate'));
        array_map($policy->views(...), $policy->profiles());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unsafeConfigs(): array
    {
        return [
            'sql on one record' => [['db-gate.profiles.support.sql' => true]],
            'sql on a shared table' => [['db-gate.resources.payments.tenant_column' => 'company_id']],
            'unknown rule' => [['db-gate.resources.orders.fields.email' => 'visible']],
            'unknown mask' => [['db-gate.resources.orders.fields.email' => ['rule' => 'partial', 'mask' => 'none']]],
            'filter on a masked field' => [['db-gate.resources.orders.fields.email' => ['rule' => 'partial', 'mask' => 'initial', 'allow' => ['filter']]]],
            'relation to nothing' => [['db-gate.resources.orders.relations.x' => ['resource' => 'nope', 'local' => 'id', 'foreign' => 'id']]],
            'relation on an unlisted column' => [['db-gate.resources.orders.relations.x' => ['resource' => 'payments', 'local' => 'id', 'foreign' => 'secret_id']]],
            'field name with sql' => [['db-gate.resources.orders.fields.x` FROM users' => 'clear']],
            'definer with sql' => [['db-gate.database.definer' => "a'@'b"]],
        ];
    }

    public function test_the_views_keep_using_the_indexes_of_the_real_tables(): void
    {
        DB::table('payments')->insert(array_map(fn (int $i): array => ['order_id' => $i, 'status' => 'ok'], range(100, 1100)));
        DB::statement('ANALYZE TABLE payments');

        $plan = (array) DB::select('EXPLAIN SELECT * FROM dbg_support_payments WHERE order_id = 500')[0];

        $this->assertSame('payments_order_id_index', $plan['key']);
        $this->assertLessThan(10, $plan['rows']);
    }

    private function useTwoTenants(): void
    {
        foreach (['orders', 'payments', 'events'] as $table) {
            DB::statement("CREATE TABLE db_gate_test_other.{$table} LIKE db_gate_test.{$table}");
            DB::statement("INSERT INTO db_gate_test_other.{$table} SELECT * FROM db_gate_test.{$table}");
        }
        DB::table('db_gate_test_other.orders')->update(['status' => 'other-tenant']);
        Schema::create('tenants', function ($table): void {
            $table->string('id')->primary();
            $table->string('connection');
        });
        DB::table('tenants')->insert([['id' => 'a', 'connection' => 'mysql'], ['id' => 'b', 'connection' => 'other']]);
        config(['db-gate.tenant_resolver' => StanclTenantResolver::class, 'tenancy.tenant_model' => FakeTenant::class]);
        $this->assertSame(0, Artisan::call('db-gate:views', ['--apply' => true, '--grant' => true]), Artisan::output());
    }

    private function openTenant(string $profile, string $tenant): Investigation
    {
        $isRecord = $profile === 'support';
        $this->app->forgetScopedInstances();

        return app(Investigations::class)->open($this->person, $this->person->tokens()->firstOrFail(),
            new InvestigationRequest($profile, $tenant, $isRecord ? 'orders' : null, $isRecord ? '1' : null), 'Checking one tenant only');
    }
}

/** The part of a stancl/tenancy tenant that the resolver uses. */
class FakeTenant extends Model
{
    protected $table = 'tenants';

    protected $keyType = 'string';

    public $incrementing = false;

    public function getTenantKey(): string
    {
        return $this->id;
    }

    public function database(): object
    {
        return new class($this->getAttributes()['connection'])
        {
            public function __construct(private readonly string $name) {}

            /** @return array<string, mixed> */
            public function connection(): array
            {
                return config("database.connections.{$this->name}");
            }
        };
    }
}
