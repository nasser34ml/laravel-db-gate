<?php

namespace ThirtyFourML\DbGate\Tests;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use PDO;
use PragmaRX\Google2FA\Google2FA;
use ThirtyFourML\DbGate\DbGateServiceProvider;
use ThirtyFourML\DbGate\InvestigationRequest;
use ThirtyFourML\DbGate\Investigations;
use ThirtyFourML\DbGate\Models\Investigation;

/** Runs against a real MySQL or MariaDB server. It creates and drops its own databases and users, all named db_gate_test*. */
abstract class TestCase extends Orchestra
{
    protected const EMAIL = 'canary.person@example.test';

    protected const NAME = 'CANARYNAME';

    protected const PASSWORD = 'CANARYPASSWORD';

    protected User $person;

    protected string $token;

    protected function getPackageProviders($app): array
    {
        return [SanctumServiceProvider::class, McpServiceProvider::class, DbGateServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $server = ['driver' => 'mysql', 'host' => env('DB_GATE_TEST_HOST'), 'port' => env('DB_GATE_TEST_PORT'), 'username' => env('DB_GATE_TEST_USERNAME'), 'password' => env('DB_GATE_TEST_PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];

        $root = new PDO("mysql:host={$server['host']};port={$server['port']}", $server['username'], $server['password']);
        foreach (['db_gate_test', 'db_gate_test_other'] as $database) {
            $root->exec("DROP DATABASE IF EXISTS {$database}");
            $root->exec("CREATE DATABASE {$database}");
        }
        foreach (['db_gate_test_s', 'db_gate_test_e'] as $user) {
            $root->exec("DROP USER IF EXISTS '{$user}'@'%'");
            $root->exec("CREATE USER '{$user}'@'%' IDENTIFIED BY 'secret'");
        }

        tap($app['config'], function (Repository $config) use ($server): void {
            $config->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
            $config->set('app.timezone', 'Africa/Cairo');
            $config->set('database.default', 'mysql');
            $config->set('database.connections.mysql', $server + ['database' => 'db_gate_test']);
            $config->set('database.connections.other', $server + ['database' => 'db_gate_test_other']);
            $config->set('auth.providers.users.model', User::class);
            $config->set('cache.default', 'array');

            $gate = require __DIR__.'/../config/db-gate.php';
            $gate['enabled'] = true;
            $gate['profiles']['support']['reader'] = ['username' => 'db_gate_test_s', 'password' => 'secret'];
            $gate['profiles']['engineer']['reader'] = ['username' => 'db_gate_test_e', 'password' => 'secret'];
            $gate['profiles']['support']['two_factor'] = $gate['profiles']['engineer']['two_factor'] = false;
            $gate['named'] = [FailedPayments::class];
            $gate['resources'] = $this->resources();
            $config->set('db-gate', $gate);
        });
    }

    /** @return array<string, mixed> */
    protected function resources(): array
    {
        return [
            'orders' => [
                'table' => 'orders', 'root' => true, 'soft_deletes' => true, 'description' => 'Customer orders',
                'fields' => [
                    'id' => 'internal',
                    'status' => ['rule' => 'clear', 'allow' => ['filter', 'group', 'sort']],
                    'total' => ['rule' => 'clear', 'allow' => ['range', 'sort']],
                    'created_at' => ['rule' => 'clear', 'allow' => ['range', 'sort']],
                    'email' => ['rule' => 'partial', 'mask' => 'initial'],
                    'customer_name' => 'hidden',
                    'note' => 'clear',
                ],
                'relations' => ['payments' => ['resource' => 'payments', 'local' => 'id', 'foreign' => 'order_id']],
            ],
            'payments' => [
                'table' => 'payments',
                'fields' => [
                    'id' => ['rule' => 'clear', 'allow' => ['filter']],
                    'order_id' => 'internal',
                    'status' => ['rule' => 'clear', 'allow' => ['filter', 'group']],
                    'reason' => ['rule' => 'clear', 'allow' => ['filter', 'group']],
                    'created_at' => ['rule' => 'clear', 'allow' => ['range', 'sort']],
                ],
                'relations' => [
                    'order' => ['resource' => 'orders', 'local' => 'order_id', 'foreign' => 'id'],
                    'events' => ['resource' => 'events', 'local' => 'id', 'foreign' => 'subject_id'],
                ],
            ],
            'events' => [
                'table' => 'events', 'where' => ['subject_type' => 'App\\Models\\Payment'],
                'fields' => ['id' => 'internal', 'subject_id' => 'internal', 'code' => 'clear'],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/sanctum/database/migrations');
        $this->artisan('migrate')->run();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('two_factor_secret')->nullable();
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('status')->index();
            $table->decimal('total');
            $table->string('customer_name');
            $table->string('ref')->nullable();
            $table->string('email');
            $table->string('password');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->index();
            $table->string('status');
            $table->string('reason')->nullable();
            $table->timestamps();
        });
        Schema::create('events', function (Blueprint $table): void {
            $table->id();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->string('code');
        });

        foreach ([1 => 'pending', 2 => 'paid', 3 => 'paid'] as $id => $status) {
            DB::table('orders')->insert(['id' => $id, 'status' => $status, 'total' => $id * 100, 'customer_name' => self::NAME.$id, 'email' => $id === 1 ? self::EMAIL : "other{$id}@example.test", 'password' => self::PASSWORD, 'note' => null, 'created_at' => "2026-12-0{$id} 23:30:00", 'deleted_at' => $id === 3 ? now() : null]);
        }
        DB::table('payments')->insert([
            ['id' => 11, 'order_id' => 1, 'status' => 'failed', 'reason' => 'card_declined', 'created_at' => '2026-12-30 00:30:00'],
            ['id' => 12, 'order_id' => 1, 'status' => 'failed', 'reason' => 'timeout', 'created_at' => '2026-12-30 23:59:59'],
            ['id' => 21, 'order_id' => 2, 'status' => 'failed', 'reason' => 'timeout', 'created_at' => '2026-12-30 12:00:00'],
            ['id' => 22, 'order_id' => 2, 'status' => 'ok', 'reason' => null, 'created_at' => '2026-12-31 00:00:00'],
        ]);
        DB::table('events')->insert([
            ['subject_type' => 'App\\Models\\Payment', 'subject_id' => 11, 'code' => 'gateway_5xx'],
            ['subject_type' => 'App\\Models\\Order', 'subject_id' => 11, 'code' => 'WRONG_TYPE'],
        ]);

        $this->person = User::create(['name' => 'Agent owner']);
        $this->token = $this->person->createToken('agent', ['db-gate'], now()->addDay())->plainTextToken;
        foreach (['db-gate.console', 'db-gate.open', 'db-gate.review'] as $ability) {
            Gate::define($ability, fn (): bool => true);
        }

        $this->assertSame(0, Artisan::call('db-gate:views', ['--apply' => true, '--grant' => true]), Artisan::output());
    }

    protected function open(string $profile = 'support', ?string $key = '1', ?string $code = null): Investigation
    {
        $this->app->forgetScopedInstances();

        return app(Investigations::class)->open(
            $this->person, $this->person->tokens()->firstOrFail(),
            new InvestigationRequest($profile, null, $profile === 'support' ? 'orders' : null, $profile === 'support' ? $key : null),
            'Checking why this order is pending', $code,
        );
    }

    /** @param  array<string, mixed>  $body */
    protected function agent(string $method, string $path, array $body = []): TestResponse
    {
        $this->app->forgetScopedInstances(); // every real request starts without them

        return $this->withToken($this->token)->json($method, "/db-gate/v1/{$path}", $body);
    }

    /** @param  array<int, mixed>  $bindings */
    protected function sql(string $sql, array $bindings = []): TestResponse
    {
        return $this->agent('POST', 'sql', ['sql' => $sql, 'bindings' => $bindings]);
    }

    protected function code(string $secret): string
    {
        return app(Google2FA::class)->getCurrentOtp($secret);
    }
}
