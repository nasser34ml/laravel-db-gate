<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;
use ThirtyFourML\DbGate\Recording\Recorder;

class PruneCommand extends Command
{
    protected $signature = 'db-gate:prune';

    protected $description = 'Delete old stored results, and later the call records themselves';

    public function handle(Recorder $recorder): int
    {
        $pruned = $recorder->prune();
        $this->components->info("Removed {$pruned['payloads']} stored results and {$pruned['calls']} call records.");

        return self::SUCCESS;
    }
}
