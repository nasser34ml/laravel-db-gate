<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Database\Eloquent\Model;

trait FindsPerson
{
    /** By id or email, in the model of the guard that /db-gate uses. */
    private function person(): ?Model
    {
        $guard = config('db-gate.routes.login_guard') ?? config('auth.defaults.guard');
        $model = $this->option('model') ?? config('auth.providers.'.config("auth.guards.{$guard}.provider").'.model');
        $user = $this->argument('user');

        return str_contains($user, '@') ? $model::query()->where('email', $user)->first() : $model::query()->find($user);
    }
}
