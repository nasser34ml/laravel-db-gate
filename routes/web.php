<?php

use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use ThirtyFourML\DbGate\Http\AgentController;
use ThirtyFourML\DbGate\Http\AuthenticateAgent;
use ThirtyFourML\DbGate\Http\ConsoleController;
use ThirtyFourML\DbGate\Http\EnsureEnabled;
use ThirtyFourML\DbGate\Http\LoginController;
use ThirtyFourML\DbGate\Http\RequireLogin;
use ThirtyFourML\DbGate\Mcp\DbGateServer;

// Name each controller in full. With Route::controller(), a bare 'schema' is taken for the
// global Schema alias as soon as the app has used it, and the app stops booting.
$options = array_filter(['prefix' => config('db-gate.routes.prefix'), 'domain' => config('db-gate.routes.domain')]);
$agent = [AuthenticateAgent::class, ...config('db-gate.routes.agent_middleware')];
$console = config('db-gate.routes.console_middleware');
$hasLogin = (bool) config('db-gate.routes.login');

if ($hasLogin) {
    $public = array_values(array_filter($console, fn (string $name): bool => $name !== 'auth' && ! str_starts_with($name, 'auth:')));
    $console = [...$public, RequireLogin::class];

    Route::group($options, function () use ($public): void {
        Route::middleware([EnsureEnabled::class, ...$public])->group(function (): void {
            Route::get('login', [LoginController::class, 'show'])->name('db-gate.login');
            Route::post('login', [LoginController::class, 'login']);
            Route::post('logout', [LoginController::class, 'logout'])->name('db-gate.logout');
        });
    });
}

Route::group($options, function () use ($agent, $console): void {
    Route::prefix('v1')->middleware($agent)->group(function (): void {
        Route::get('schema', [AgentController::class, 'schema']);
        Route::get('schema/{resource}', [AgentController::class, 'describe']);
        Route::post('query', [AgentController::class, 'query']);
        Route::post('sql', [AgentController::class, 'sql']);
        Route::post('validate', [AgentController::class, 'validate']);
        Route::get('investigations', [AgentController::class, 'investigations']);
        Route::post('investigations/{name}/run', [AgentController::class, 'run']);
    });

    if (class_exists(Mcp::class)) {
        Mcp::web('mcp', DbGateServer::class)->middleware($agent);
    }

    Route::middleware([EnsureEnabled::class, ...$console])->name('db-gate.')->group(function (): void {
        Route::get('/', [ConsoleController::class, 'index'])->name('console');
        Route::post('tokens', [ConsoleController::class, 'createToken'])->name('tokens.create');
        Route::delete('tokens/{token}', [ConsoleController::class, 'deleteToken'])->name('tokens.delete');
        Route::post('investigations', [ConsoleController::class, 'open'])->name('open');
        Route::delete('investigations/{investigation}', [ConsoleController::class, 'revoke'])->name('revoke');
        Route::get('calls', [ConsoleController::class, 'calls'])->name('calls');
        Route::get('calls/{call}', [ConsoleController::class, 'call'])->name('call');
    });
});
