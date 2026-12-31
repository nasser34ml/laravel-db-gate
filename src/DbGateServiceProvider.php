<?php

namespace ThirtyFourML\DbGate;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Tenancy\TenantResolver;
use ThirtyFourML\DbGate\TwoFactor\TwoFactorVerifier;

class DbGateServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/db-gate.php', 'db-gate');

        // Scoped, not singletons: nothing may survive between requests under Octane.
        $this->app->scoped(Policy::class, fn (): Policy => new Policy(config('db-gate')));
        $this->app->scoped(Query\References::class);
        $this->app->bind(Database\Reader::class, fn ($app): Database\Reader => new Database\Reader(
            $app->make('db.factory'), $app->make(TenantResolver::class), $app->make(Policy::class),
        ));
        $this->app->bind(TenantResolver::class, fn ($app) => $app->make(config('db-gate.tenant_resolver')));
        $this->app->bind(TwoFactorVerifier::class, fn ($app) => $app->make(config('db-gate.two_factor.verifier')));
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'db-gate');

        // No routes at all while the package is off.
        if (config('db-gate.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/db-gate.php' => config_path('db-gate.php')], 'db-gate-config');
            $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'db-gate-migrations');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/db-gate')], 'db-gate-views');
            $this->commands([
                Console\InstallCommand::class,
                Console\ClassifyCommand::class,
                Console\ViewsCommand::class,
                Console\DoctorCommand::class,
                Console\TokenCommand::class,
                Console\TwoFactorCommand::class,
                Console\OpenCommand::class,
                Console\PruneCommand::class,
                Console\StopCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('db-gate.enabled') && config('db-gate.recording.schedule_prune')) {
                $schedule->command('db-gate:prune')->dailyAt('03:15')->onOneServer();
            }
        });
    }
}
