<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'db-gate:install';

    protected $description = 'Publish the DB Gate config and migrations';

    public function handle(): int
    {
        $this->callSilently('vendor:publish', ['--tag' => 'db-gate-config']);
        $this->callSilently('vendor:publish', ['--tag' => 'db-gate-migrations']);

        $this->components->info('Published config/db-gate.php and the migration. Nothing is enabled yet.');
        $this->components->bulletList([
            'Run: php artisan migrate',
            'Describe your tables: php artisan db-gate:classify orders payments',
            'Preview the masked views and the database user: php artisan db-gate:views --profile=support',
            'Define the gates db-gate.console, db-gate.open and db-gate.review',
            'Set DB_GATE_ENABLED=true, then run: php artisan db-gate:doctor',
        ]);

        return self::SUCCESS;
    }
}
