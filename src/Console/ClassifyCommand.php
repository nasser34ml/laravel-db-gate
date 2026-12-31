<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connectors\ConnectionFactory;
use ThirtyFourML\DbGate\Tenancy\TenantResolver;

class ClassifyCommand extends Command
{
    protected $signature = 'db-gate:classify {tables* : Tables to describe} {--tenant= : Tenant whose database to look at}';

    protected $description = 'Suggest a rule for every column, from names and types only. No row is read.';

    private const SECRET = '/pass(word|code)|secret|token|(^|_)key$|api_key|otp|pin$|hash|signature|remember|credential|iban|card|cvv/i';

    /** Often part of a public link: whoever has it can open the page. */
    private const LINK = '/(^|_)(ref|reference|uuid|ulid|slug|code|session|url|link|path)$/i';

    private const PERSONAL = '/name|email|phone|mobile|address|birth|national|passport|gender|(^|_)ip(_|$)|lat(itude)?$|lng|longitude|user_agent/i';

    public function handle(TenantResolver $tenants, ConnectionFactory $factory): int
    {
        $connection = $factory->make($tenants->connection($this->option('tenant')), 'db_gate_classify');

        foreach ($this->argument('tables') as $table) {
            $columns = $connection->getSchemaBuilder()->getColumns($table);
            if ($columns === []) {
                $this->components->error("Table [{$table}] was not found.");

                return self::FAILURE;
            }

            $names = array_column($columns, 'name');
            $this->line("'{$table}' => [");
            $this->line("    'table' => '{$table}',");
            $this->line("    'description' => 'TODO',");
            if (in_array('deleted_at', $names, true)) {
                $this->line("    'soft_deletes' => true,");
            }
            $this->line("    'fields' => [");
            foreach ($columns as $column) {
                $this->line('        '.$this->suggest($column['name'], $column['type_name']));
            }
            $this->line("    ],\n],");
        }

        $connection->disconnect();
        $this->newLine();
        $this->components->warn('These are suggestions. A person must check every "clear" before you paste them into config/db-gate.php.');

        return self::SUCCESS;
    }

    private function suggest(string $name, string $type): string
    {
        $isText = in_array($type, ['varchar', 'char', 'text', 'tinytext', 'mediumtext', 'longtext', 'json', 'blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary'], true);

        return match (true) {
            (bool) preg_match(self::SECRET, $name) => "// '{$name}' left out: looks like a secret",
            (bool) preg_match(self::PERSONAL, $name) => "// '{$name}' left out: looks personal. Use a partial mask only if agents need it",
            (bool) preg_match(self::LINK, $name) => "// '{$name}' left out: may open something as a link or code. Check before you publish it",
            $name === 'deleted_at' => "// '{$name}' left out: handled by soft_deletes",
            $name === 'id' || str_ends_with($name, '_id') => "'{$name}' => 'internal',",
            in_array($type, ['timestamp', 'datetime', 'date'], true) => "'{$name}' => ['rule' => 'clear', 'allow' => ['range', 'sort']],",
            (bool) preg_match('/(^|_)(status|state|type)$/', $name) && $type !== 'text' => "'{$name}' => ['rule' => 'clear', 'allow' => ['filter', 'group']],",
            $isText => "// '{$name}' left out: {$type} may hold anything",
            default => "'{$name}' => 'clear',",
        };
    }
}
