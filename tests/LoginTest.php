<?php

namespace ThirtyFourML\DbGate\Tests;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use ThirtyFourML\DbGate\Models\TwoFactorSecret;

class LoginTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('db-gate.routes.login', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('users', function ($table): void {
            $table->string('email')->nullable();
            $table->string('password')->nullable();
        });
        $this->person->update(['email' => 'dev@example.test', 'password' => bcrypt('right-password')]);
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    public function test_a_guest_signs_in_with_the_page_of_the_package(): void
    {
        $this->get('/db-gate')->assertRedirect('/db-gate/login');
        $this->get('/db-gate/login')->assertOk()->assertDontSee('Recorded calls');
        $this->post('/db-gate/login', ['email' => 'dev@example.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/db-gate/login', ['email' => 'dev@example.test', 'password' => 'right-password'])->assertRedirect('/db-gate');
        $this->get('/db-gate')->assertOk()->assertSee('Sign out');
        $this->post('/db-gate/logout');
        $this->get('/db-gate')->assertRedirect('/db-gate/login');
    }

    public function test_two_factor_from_the_command_guards_sign_in_and_opening(): void
    {
        Artisan::call('db-gate:two-factor', ['user' => $this->person->id]);
        $secret = TwoFactorSecret::for($this->person)->secret;
        $this->assertStringContainsString($secret, Artisan::output());
        $this->assertStringNotContainsString($secret, (string) \DB::table('db_gate_two_factor')->value('secret'));

        $login = ['email' => 'dev@example.test', 'password' => 'right-password'];
        $this->post('/db-gate/login', $login)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/db-gate/login', [...$login, 'code' => $this->code($secret)])->assertRedirect('/db-gate');

        Artisan::call('db-gate:two-factor', ['user' => $this->person->id, '--remove' => true]);
        $this->assertNull(TwoFactorSecret::for($this->person));
    }

    public function test_sign_in_attempts_are_limited(): void
    {
        foreach (range(1, 5) as $ignored) {
            $this->post('/db-gate/login', ['email' => 'dev@example.test', 'password' => 'wrong']);
        }

        $this->post('/db-gate/login', ['email' => 'dev@example.test', 'password' => 'right-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
