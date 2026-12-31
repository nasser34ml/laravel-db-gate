<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use PDOException;
use ThirtyFourML\DbGate\Database\Reader;
use ThirtyFourML\DbGate\Exceptions\PolicyException;
use ThirtyFourML\DbGate\Models\Call;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Tenancy\TenantResolver;
use Throwable;

class DoctorCommand extends Command
{
    protected $signature = 'db-gate:doctor {--tenant=* : Only these tenants}';

    protected $description = 'Check that the setup is safe. Fails with exit code 1, so you can run it in CI and after deploys';

    private bool $failed = false;

    private int $passed = 0;

    public function handle(Policy $policy, Reader $reader, TenantResolver $tenants): int
    {
        foreach (['db-gate.console', 'db-gate.open', 'db-gate.review'] as $ability) {
            $this->check("Gate {$ability} is defined", Gate::has($ability), 'Until you define it, nobody has access.');
        }
        $this->check('The record tables exist', rescue(fn (): bool => Schema::connection(config('db-gate.recording.connection'))
            ->hasTable((new Call)->getTable()), false, false), 'Run php artisan migrate.');
        $this->check('Records use their own encryption key', filled(config('db-gate.recording.key')), 'Optional: set DB_GATE_RECORD_KEY.', false);

        foreach ($policy->profiles() as $profile) {
            try {
                $resources = $policy->resources($profile);
                $policy->views($profile);
            } catch (PolicyException $e) {
                $this->check("[{$profile}] config is valid", false, $e->getMessage());

                continue;
            }

            $this->check("[{$profile}] publishes ".count($resources).' resources', $resources !== [], 'Add resources to config/db-gate.php.', false);
            $this->check("[{$profile}] needs 2FA", filter_var($policy->profile($profile)['two_factor'] ?? true, FILTER_VALIDATE_BOOL), 'Turned off in config.', app()->isProduction());
            $hasUser = $reader->hasOwnUser($profile);
            $this->check("[{$profile}] has its own database user", $hasUser, 'Set the reader username and password.', app()->isProduction() || ! config('db-gate.database.allow_app_user'));

            foreach ($hasUser && $resources !== [] ? ($this->option('tenant') ?: $tenants->tenants()) : [] as $tenant) {
                $this->database($policy, $reader, $profile, $tenant);
            }
        }

        $this->newLine();
        $this->line("  {$this->passed} checks passed.".($this->output->isVerbose() ? '' : ' Add -v to list them.'));
        $this->failed ? $this->components->error('Not safe to use yet.') : $this->components->info('Everything looks safe.');

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function database(Policy $policy, Reader $reader, string $profile, ?string $tenant): void
    {
        if ($tenant !== null && ! $this->databaseExists($tenant)) {
            $this->check("[{$profile} / {$tenant}] its database exists", false, 'Skipped. No agent can read this tenant.', false);

            return;
        }

        $label = "[{$profile}".($tenant === null ? '' : " / {$tenant}").']';

        try {
            $connection = $reader->open($profile, $tenant);
        } catch (Throwable) {
            $this->check("{$label} the database user can connect", false, 'Check its username, password and host.');

            return;
        }

        try {
            $version = rescue(fn () => $connection->table($policy->versionView($profile))->value('version'), null, false);
            $this->check("{$label} the views match the config", $version === $policy->version($profile), 'Run php artisan db-gate:views --apply, and check the grants.');

            foreach ($policy->resources($profile) as $resource) {
                $this->check("{$label} can read {$resource->view}", $this->canRead($connection, $resource->view), 'Grant SELECT on this view.');
                $this->check("{$label} cannot read the real table {$resource->table}", ! $this->canRead($connection, $resource->table), 'Remove this privilege from the user.');
            }

            $extra = $this->extraPrivileges($connection, $policy->prefix());
            $this->check("{$label} has no other privileges", $extra === [], 'Found: '.implode(' | ', $extra));
        } finally {
            $connection->disconnect();
        }
    }

    private function databaseExists(string $tenant): bool
    {
        try {
            $connection = app('db.factory')->make(app(TenantResolver::class)->connection($tenant), 'db_gate_doctor');
            $connection->getPdo();
            $connection->disconnect();

            return true;
        } catch (PDOException $e) {
            return ($e->errorInfo[1] ?? $e->getCode()) !== 1049;
        }
    }

    private function canRead(Connection $connection, string $table): bool
    {
        try {
            $connection->table($table)->limit(1)->get();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private function extraPrivileges(Connection $connection, string $prefix): array
    {
        $grants = array_map(fn (object $row): string => (string) array_values((array) $row)[0], $connection->select('SHOW GRANTS'));

        return array_values(array_filter(array_map(
            // MariaDB prints the password hash on this line.
            fn (string $grant): string => preg_replace('/ IDENTIFIED .*/', '', $grant), $grants,
        ), fn (string $grant): bool => ! preg_match('/^GRANT USAGE ON \*\.\* TO \S+$/', $grant)
            && ! preg_match('/^GRANT SELECT ON `(?:[^`]|``)+`\.`'.preg_quote($prefix, '/').'_\w+` TO \S+$/', $grant)));
    }

    private function check(string $title, bool $passed, string $help, bool $isRequired = true): void
    {
        if ($passed) {
            $this->passed++;
        }
        if ($passed && ! $this->output->isVerbose()) {
            return;
        }

        $this->components->twoColumnDetail($title, $passed ? '<fg=green>OK</>' : ($isRequired ? '<fg=red>FAIL</>' : '<fg=yellow>WARNING</>'));

        if (! $passed) {
            $this->line("    {$help}");
            $this->failed = $this->failed || $isRequired;
        }
    }
}
