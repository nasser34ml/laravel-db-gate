<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\QueryException;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Tenancy\TenantResolver;

class ViewsCommand extends Command
{
    protected $signature = 'db-gate:views
        {--apply : Create the views. Without this, the SQL is only printed}
        {--grant : With --apply, also run the GRANT statements}
        {--host=% : Host of the reader user in the GRANT statements}
        {--profile=* : Only these profiles}
        {--tenant=* : Only these tenants}';

    protected $description = 'Build the masked views in your existing database, and the grants for the read-only user';

    public function handle(Policy $policy, TenantResolver $tenants, ConnectionFactory $factory): int
    {
        if (! preg_match('/^[\w.%-]+$/', $this->option('host'))) {
            $this->components->error('The host contains characters that are not allowed.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($this->option('tenant') ?: $tenants->tenants() as $tenant) {
            $connection = $factory->make($tenants->connection($tenant), 'db_gate_views');

            try {
                $this->build($connection, $policy, $tenant);
            } catch (QueryException $e) {
                if ($tenant !== null && ($e->errorInfo[1] ?? null) === 1049) {
                    $this->components->warn("{$tenant}: skipped, its database does not exist.");

                    continue;
                }
                $failed = true;
                $this->components->error(($tenant ?? 'Database').': '.$e->getPrevious()?->getMessage());
            } finally {
                $connection->disconnect();
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function build(Connection $connection, Policy $policy, ?string $tenant): void
    {
        $database = $connection->getDatabaseName();
        $statements = [];
        $grants = [];

        foreach ($this->option('profile') ?: $policy->profiles() as $profile) {
            $views = $policy->views($profile);
            $user = $policy->profile($profile)['reader']['username'] ?? null;

            // First the version goes, so a half-finished build can never be used. It is created again last.
            $statements[] = 'DROP VIEW IF EXISTS `'.$policy->versionView($profile).'`';
            foreach (array_diff($this->existing($connection, $policy, $profile), array_keys($views)) as $old) {
                $statements[] = "DROP VIEW IF EXISTS `{$old}`";
            }
            array_push($statements, ...array_values($views));

            foreach (array_keys($views) as $view) {
                $grants[] = 'GRANT SELECT ON `'.str_replace('`', '``', $database)."`.`{$view}` TO '".str_replace(['\\', "'"], ['\\\\', "''"], $user ?? 'db_gate_reader')."'@'{$this->option('host')}'";
            }
        }

        if (! $this->option('apply')) {
            $this->line('-- '.($tenant === null ? $database : "tenant {$tenant} ({$database})").': views, run by your normal application or migration user');
            $this->line(implode(";\n", $statements).';');
            $this->line("\n-- grants, run by a database administrator after creating the reader user");
            $this->line(implode(";\n", array_unique($grants)).";\n");

            return;
        }

        foreach ([...$statements, ...($this->option('grant') ? array_unique($grants) : [])] as $statement) {
            $connection->statement($statement);
        }
        $this->components->info(($tenant ?? $database).': '.count($statements).' statements applied.');
    }

    /** @return list<string> */
    private function existing(Connection $connection, Policy $policy, string $profile): array
    {
        $prefix = $policy->prefix()."_{$profile}_";
        $names = array_column($connection->select('SELECT table_name AS name FROM information_schema.views WHERE table_schema = DATABASE()'), 'name');

        // "dbg_support_" also starts "dbg_support_lead_orders", so leave the views of longer profile names alone.
        $longer = array_filter($policy->profiles(), fn (string $other): bool => str_starts_with($other, "{$profile}_"));

        return array_values(array_filter($names, fn (string $name): bool => str_starts_with($name, $prefix)
            && ! array_filter($longer, fn (string $other): bool => str_starts_with($name, $policy->prefix()."_{$other}_"))));
    }
}
