<?php

namespace ThirtyFourML\DbGate\Tests;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Models\Call;
use ThirtyFourML\DbGate\Models\Investigation;
use ThirtyFourML\DbGate\Recording\Recorder;

class AccessTest extends TestCase
{
    public function test_a_token_alone_can_do_nothing(): void
    {
        $this->agent('GET', 'schema')->assertForbidden()->assertJsonPath('error', 'no_investigation');
        $this->assertSame('no_investigation', Call::query()->sole()->reason);
    }

    public function test_only_a_real_agent_token_is_accepted(): void
    {
        $this->open();
        $wildcard = $this->person->createToken('app')->plainTextToken;
        $expired = $this->person->createToken('old', ['db-gate'], now()->subMinute())->plainTextToken;

        $this->actingAs($this->person)->getJson('/db-gate/v1/schema')->assertUnauthorized();
        $this->withToken($wildcard)->getJson('/db-gate/v1/schema')->assertUnauthorized();
        $this->withToken($expired)->getJson('/db-gate/v1/schema')->assertUnauthorized();
        $this->agent('GET', 'schema')->assertOk();
    }

    public function test_the_routes_load_in_an_app_that_has_used_the_global_schema_alias(): void
    {
        $this->assertTrue(class_exists('Schema'));

        require __DIR__.'/../routes/web.php';

        $this->open();
        $this->agent('GET', 'schema')->assertOk();
    }

    public function test_access_ends_on_expiry_revocation_and_lost_permission(): void
    {
        $investigation = $this->open();
        $this->agent('GET', 'schema')->assertOk();

        Gate::define('db-gate.open', fn (): bool => false);
        $this->agent('GET', 'schema')->assertForbidden()->assertJsonPath('error', 'not_allowed');
        Gate::define('db-gate.open', fn (): bool => true);

        $investigation->update(['expires_at' => now()->subSecond()]);
        $this->agent('GET', 'schema')->assertForbidden()->assertJsonPath('error', 'no_investigation');

        $investigation->update(['expires_at' => now()->addHour()]);
        $this->artisan('db-gate:stop')->assertSuccessful();
        $this->agent('GET', 'schema')->assertForbidden();
    }

    public function test_the_agent_picks_between_open_investigations(): void
    {
        $this->open();
        $second = $this->open('support', '2');

        $choice = $this->agent('GET', 'schema')->assertStatus(409)->assertJsonPath('error', 'choose_investigation');
        $this->assertStringContainsString("{$second->id} (support, orders 2)", $choice->json('hint'));
        $this->withHeader('X-DbGate-Investigation', $second->id)->agent('POST', 'query', ['resource' => 'orders'])->assertJsonPath('rows.0.status', 'paid');
    }

    public function test_another_persons_investigation_cannot_be_used(): void
    {
        $investigation = $this->open();
        $other = User::create(['name' => 'Other'])->createToken('agent', ['db-gate'], now()->addDay())->plainTextToken;

        $this->withToken($other)->withHeader('X-DbGate-Investigation', $investigation->id)->getJson('/db-gate/v1/schema')
            ->assertForbidden()->assertJsonPath('error', 'no_investigation');
    }

    public function test_two_factor_guards_every_opening(): void
    {
        config(['db-gate.profiles.support.two_factor' => true]);
        $this->assertRefused('two_factor_not_set_up', '123456');

        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $this->person->update(['two_factor_secret' => encrypt($secret)]);
        $this->assertRefused('two_factor_failed', null);

        $code = $this->code($secret);
        $this->assertTrue($this->open(code: $code)->isActive());
        $this->assertRefused('two_factor_failed', $code); // the same code works once

        foreach (range(1, 4) as $ignored) {
            $this->assertRefused('two_factor_failed', 'abcdef');
        }
        $this->assertRefused('two_factor_locked', 'abcdef');
        $this->assertStringNotContainsString($code, json_encode(Call::query()->get()->map(fn (Call $call) => app(Recorder::class)->reveal($call->request))));
    }

    public function test_opening_needs_a_valid_request(): void
    {
        $this->assertRefused('invalid_request', null, key: null);
        Gate::define('db-gate.open', fn (User $user, $request): bool => $request->key !== '2');
        $this->assertRefused('not_allowed', null, key: '2');
    }

    public function test_every_call_is_recorded_with_what_the_agent_sent_and_received(): void
    {
        $investigation = $this->open('engineer');
        $response = $this->sql("SELECT status FROM dbg_engineer_orders WHERE status = 'paid'")->assertOk();

        $call = Call::query()->where('operation', 'sql')->sole();
        $this->assertSame($response->json('call_id'), $call->id);
        $this->assertSame([$investigation->id, 'ok', 1, ['orders'], 'rest'], [$call->investigation_id, $call->status, $call->row_count, $call->resources, $call->transport]);
        $this->assertSame('SELECT status FROM dbg_engineer_orders WHERE status = ?', $call->shape);
        $this->assertStringNotContainsString('paid', $call->request.$call->response);
        $this->assertSame("SELECT status FROM dbg_engineer_orders WHERE status = 'paid'", app(Recorder::class)->reveal($call->request)['sql']);
        $this->assertSame($response->json(), app(Recorder::class)->reveal($call->response));

        $this->sql("SELECT 'secret-value' FROM orders")->assertStatus(422);
        $refused = Call::query()->latest('id')->first();
        $this->assertSame(['refused', 'sql_refused'], [$refused->status, $refused->reason]);
        $this->assertSame("SELECT 'secret-value' FROM orders", app(Recorder::class)->reveal($refused->request)['sql']);
    }

    public function test_no_record_means_no_answer(): void
    {
        $this->open();
        Schema::rename('db_gate_calls', 'db_gate_calls_gone');

        $this->agent('POST', 'query', ['resource' => 'orders'])->assertStatus(503)->assertJsonPath('error', 'audit_unavailable')->assertJsonMissingPath('rows');
    }

    public function test_old_results_go_first_and_records_later(): void
    {
        $this->open();
        $this->agent('GET', 'schema');
        Call::query()->toBase()->update(['created_at' => now()->subDays(15)]);
        $this->artisan('db-gate:prune')->assertSuccessful();
        $this->assertSame(2, Call::query()->whereNull('request')->whereNull('response')->count());

        Call::query()->toBase()->update(['created_at' => now()->subDays(91)]);
        $this->artisan('db-gate:prune')->assertSuccessful();
        $this->assertSame(0, Call::query()->count());
    }

    public function test_a_changed_rule_blocks_reads_until_the_views_are_rebuilt(): void
    {
        $old = $this->open();
        config(['db-gate.resources.orders.fields.total' => 'hidden']);
        $this->agent('POST', 'query', ['resource' => 'orders'])->assertStatus(409)->assertJsonPath('error', 'policy_changed');

        $old->update(['revoked_at' => now()]);
        $this->open();
        $this->agent('POST', 'query', ['resource' => 'orders'])->assertStatus(503)->assertJsonPath('error', 'views_outdated');

        Artisan::call('db-gate:views', ['--apply' => true]);
        $this->agent('POST', 'query', ['resource' => 'orders'])->assertOk()->assertJsonPath('rows.0.total', '[hidden]');
    }

    public function test_better_descriptions_do_not_close_investigations(): void
    {
        $this->open();
        config(['db-gate.resources.orders.description' => 'New words', 'db-gate.resources.orders.fields.total.description' => 'In EGP']);

        $this->agent('POST', 'query', ['resource' => 'orders'])->assertOk();
    }

    public function test_doctor_passes_when_safe_and_fails_when_not(): void
    {
        $this->assertSame(0, Artisan::call('db-gate:doctor'), Artisan::output());

        DB::statement("GRANT SELECT, UPDATE ON db_gate_test.orders TO 'db_gate_test_s'@'%'");
        $this->assertSame(1, Artisan::call('db-gate:doctor'));
        $this->assertStringContainsString('Remove this privilege', Artisan::output());
    }

    public function test_a_dropped_resource_loses_its_view_and_a_new_column_stays_out(): void
    {
        Schema::table('orders', fn ($table) => $table->string('new_secret')->default(self::PASSWORD));
        $this->open();
        $this->assertStringNotContainsString(self::PASSWORD, $this->agent('POST', 'query', ['resource' => 'orders'])->assertOk()->getContent());

        config(['db-gate.resources.payments.relations' => ['order' => config('db-gate.resources.payments.relations.order')], 'db-gate.resources.events' => null]);
        config(['db-gate.resources' => array_filter(config('db-gate.resources'))]);
        $this->app->forgetScopedInstances();
        Artisan::call('db-gate:views', ['--apply' => true]);
        $this->assertNotContains('dbg_support_events', array_map(fn ($row) => array_values((array) $row)[0], DB::select('SHOW TABLES')));
    }

    public function test_the_console_opens_reviews_and_closes(): void
    {
        $this->actingAs($this->person)->withoutMiddleware(ValidateCsrfToken::class);
        $token = $this->person->tokens()->firstOrFail();

        $this->get('/db-gate')->assertOk()->assertSee('Start an investigation');
        $this->post('/db-gate/tokens', ['name' => 'New', 'days' => 5])->assertRedirect('/db-gate')->assertSessionHas('token');
        $this->post('/db-gate/investigations', ['token' => (string) $token->id, 'profile' => 'support', 'resource' => 'orders', 'key' => '1', 'purpose' => 'Customer says it is paid <b>'])
            ->assertRedirect('/db-gate')->assertSessionHasNoErrors();
        $this->get('/db-gate')->assertSee('Customer says it is paid <b>');
        $id = $this->agent('POST', 'query', ['resource' => 'orders'])->json('call_id');

        $this->get('/db-gate/calls')->assertOk()->assertSee($id);
        $this->get("/db-gate/calls/{$id}")->assertOk()->assertSee('[hidden]');
        $this->assertSame(1, Call::query()->where('operation', 'review')->count());
        $this->delete('/db-gate/investigations/'.Investigation::query()->sole()->id)->assertRedirect();
        $this->assertFalse(Investigation::query()->sole()->isActive());

        Gate::define('db-gate.review', fn (): bool => false);
        $this->get("/db-gate/calls/{$id}")->assertForbidden();
    }

    public function test_classify_never_suggests_a_secret_as_clear(): void
    {
        Artisan::call('db-gate:classify', ['tables' => ['orders', 'users']]);
        $output = Artisan::output();

        $this->assertStringContainsString("'status' => ['rule' => 'clear', 'allow' => ['filter', 'group']]", $output);
        $this->assertStringContainsString("// 'password' left out", $output);
        $this->assertStringContainsString("// 'email' left out", $output);
        $this->assertStringContainsString("// 'ref' left out: may open", $output);
        $this->assertStringContainsString("// 'two_factor_secret' left out", $output);
    }

    private function assertRefused(string $reason, ?string $code, ?string $key = '1'): void
    {
        try {
            $this->open('support', $key, $code);
            $this->fail('It opened.');
        } catch (GateException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }
}
