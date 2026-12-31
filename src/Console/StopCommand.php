<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;
use ThirtyFourML\DbGate\Models\Investigation;

class StopCommand extends Command
{
    protected $signature = 'db-gate:stop';

    protected $description = 'Emergency stop: close every open investigation now';

    public function handle(): int
    {
        $closed = Investigation::query()->active()->update(['revoked_at' => now()]);
        $this->components->info("Closed {$closed} investigations. To block new ones too, set DB_GATE_ENABLED=false.");

        return self::SUCCESS;
    }
}
