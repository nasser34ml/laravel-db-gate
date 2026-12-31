<?php

namespace ThirtyFourML\DbGate\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\ConfigurationUrlParser;
use PDO;
use Pdo\Mysql;
use PDOException;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Exceptions\PolicyException;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Tenancy\TenantResolver;

/** Opens a fresh, restricted connection for one call and always closes it. */
class Reader
{
    public function __construct(
        private readonly ConnectionFactory $factory,
        private readonly TenantResolver $tenants,
        private readonly Policy $policy,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $work
     * @return T
     */
    public function run(string $profile, ?string $tenant, Closure $work): mixed
    {
        try {
            $connection = $this->open($profile, $tenant);

            try {
                $this->assertViewsAreCurrent($connection, $profile);

                return $work($connection);
            } finally {
                try {
                    $connection->getPdo()->exec('ROLLBACK');
                } finally {
                    $connection->disconnect();
                }
            }
        } catch (QueryException|PDOException $e) {
            throw $this->translate($e);
        }
    }

    /** Also used by db-gate:doctor. */
    public function open(string $profile, ?string $tenant): Connection
    {
        $config = $this->config($profile, $tenant);
        $connection = $this->factory->make($config, 'db_gate_reader');
        // No event dispatcher: Telescope and query listeners must not copy the agent's queries.
        $connection->unsetEventDispatcher();

        $seconds = $this->policy->limit($profile, 'seconds');
        $pdo = $connection->getPdo();
        $isMariaDb = str_contains((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB');

        foreach ([
            // A fixed mode, so the SQL guard and the server always read quotes and operators the same way.
            "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
            $isMariaDb ? "SET SESSION max_statement_time = {$seconds}" : 'SET SESSION max_execution_time = '.($seconds * 1000),
            "SET SESSION lock_wait_timeout = {$seconds}",
            'SET SESSION group_concat_max_len = 4096',
            'START TRANSACTION READ ONLY',
        ] as $statement) {
            $pdo->exec($statement);
        }

        return $connection;
    }

    public function hasOwnUser(string $profile): bool
    {
        return filled($this->policy->profile($profile)['reader']['username'] ?? null);
    }

    /** @return array<string, mixed> */
    private function config(string $profile, ?string $tenant): array
    {
        $config = (new ConfigurationUrlParser)->parseConfiguration($this->tenants->connection($tenant));

        if (! in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            throw new PolicyException('Laravel DB Gate supports MySQL and MariaDB only.');
        }

        $settings = $this->policy->profile($profile);

        if ($this->hasOwnUser($profile)) {
            $config['username'] = $settings['reader']['username'];
            $config['password'] = $settings['reader']['password'] ?? '';
        } elseif (($settings['sql'] ?? false) || ! config('db-gate.database.allow_app_user')) {
            throw new GateException('reader_not_configured', 'The read-only database user is not set up. Ask an administrator to run db-gate:doctor.', 503);
        }

        if (isset($config['read']['host'])) {
            $config['host'] = $config['read']['host'];
        }
        unset($config['read'], $config['write'], $config['sticky']);

        $config['name'] = 'db_gate_reader';
        $config['prefix'] = '';
        $config['options'] = [
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => 5,
            $this->multiStatements() => false,
        ] + ($config['options'] ?? []);

        return $config;
    }

    private function multiStatements(): int
    {
        return class_exists(Mysql::class) ? Mysql::ATTR_MULTI_STATEMENTS : constant('PDO::MYSQL_ATTR_MULTI_STATEMENTS');
    }

    /** A rule changed in config does nothing until the views are rebuilt, so old views must not be used. */
    private function assertViewsAreCurrent(Connection $connection, string $profile): void
    {
        try {
            $version = $connection->table($this->policy->versionView($profile))->value('version');
        } catch (QueryException $e) {
            $version = in_array($e->errorInfo[1] ?? null, [1142, 1146], true) ? null : throw $e;
        }

        if ($version !== $this->policy->version($profile)) {
            throw new GateException('views_outdated', 'The masked views do not match the current policy. Ask an administrator to run db-gate:views --apply.', 503);
        }
    }

    private function translate(QueryException|PDOException $e): GateException
    {
        return match ($e->errorInfo[1] ?? null) {
            1054 => new GateException('unknown_column', 'A column does not exist in that view. Check the schema.'),
            1142, 1143, 1146, 1044 => new GateException('no_access', 'A table in the query is not available. Use only the views in the schema.', 403),
            1064 => new GateException('sql_invalid', 'The database could not read this SQL. Check the syntax for MySQL 8.'),
            1055, 1140 => new GateException('sql_invalid', 'Every selected column must be in GROUP BY or inside an aggregate.'),
            1052 => new GateException('sql_invalid', 'A column name is ambiguous. Add the table alias.'),
            1205, 1969, 3024, 1317 => new GateException('timeout', 'The query took too long. Filter on an indexed column or a shorter period.'),
            1045, 1698, 2002, 2006, 2013 => new GateException('database_unavailable', 'The database is not reachable for this profile. Ask an administrator to run db-gate:doctor.', 503),
            default => new GateException('query_failed', 'The database refused this query. Simplify it and try again.'),
        };
    }
}
