<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;
use ThirtyFourML\DbGate\Investigations;

class TokenCommand extends Command
{
    use FindsPerson;

    protected $signature = 'db-gate:token {user : Id or email of the person who owns the agent} {name : A label, such as "Claude Code laptop"} {--days=30} {--model= : User model, default: the one that signs in at /db-gate}';

    protected $description = 'Create an agent token. It can do nothing until its owner opens an investigation';

    public function handle(): int
    {
        $person = $this->person();

        if ($person === null || ! method_exists($person, 'createToken')) {
            $this->components->error($person === null ? 'This user does not exist.' : 'Add the HasApiTokens trait to the user model.');

            return self::FAILURE;
        }

        $days = min(90, max(1, (int) $this->option('days')));
        $this->components->warn("Shown once. Expires in {$days} days.");
        $this->line($person->createToken($this->argument('name'), [Investigations::ABILITY], now()->addDays($days))->plainTextToken);

        return self::SUCCESS;
    }
}
