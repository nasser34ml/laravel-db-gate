<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;
use Laravel\Sanctum\Sanctum;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\InvestigationRequest;
use ThirtyFourML\DbGate\Investigations;

class OpenCommand extends Command
{
    protected $signature = 'db-gate:open {token : Token id, the number before the "|"} {profile} {purpose} {--tenant=} {--resource=} {--key=}';

    protected $description = 'Open an investigation from the terminal. If the profile needs 2FA, it asks for the code';

    public function handle(Investigations $investigations): int
    {
        $token = (Sanctum::$personalAccessTokenModel)::query()->find($this->argument('token'));
        if ($token?->tokenable === null) {
            $this->components->error('This token does not exist.');

            return self::FAILURE;
        }

        $needsCode = filter_var(config("db-gate.profiles.{$this->argument('profile')}.two_factor", true), FILTER_VALIDATE_BOOL);

        try {
            $investigation = $investigations->open(
                $token->tokenable, $token,
                new InvestigationRequest($this->argument('profile'), $this->option('tenant'), $this->option('resource'), $this->option('key')),
                $this->argument('purpose'),
                $needsCode ? (string) $this->secret('2FA code') : null,
            );
        } catch (GateException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Investigation {$investigation->id} is open until {$investigation->expires_at}.");

        return self::SUCCESS;
    }
}
