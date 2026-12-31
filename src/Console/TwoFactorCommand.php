<?php

namespace ThirtyFourML\DbGate\Console;

use Illuminate\Console\Command;
use PragmaRX\Google2FA\Google2FA;
use ThirtyFourML\DbGate\Models\TwoFactorSecret;

class TwoFactorCommand extends Command
{
    use FindsPerson;

    protected $signature = 'db-gate:two-factor {user : Id or email of the person} {--model= : User model, default: the one that signs in at /db-gate} {--remove : Remove the secret}';

    protected $description = 'Set up 2FA for a person whose app has no 2FA. Replaces an earlier secret from this command';

    public function handle(Google2FA $google2fa): int
    {
        $person = $this->person();

        if ($person === null) {
            $this->components->error('This user does not exist.');

            return self::FAILURE;
        }

        $owner = ['owner_type' => $person->getMorphClass(), 'owner_id' => (string) $person->getKey()];

        if ($this->option('remove')) {
            TwoFactorSecret::query()->where($owner)->delete();
            $this->components->info('Removed.');

            return self::SUCCESS;
        }

        $secret = $google2fa->generateSecretKey(32);
        TwoFactorSecret::query()->updateOrCreate($owner, ['secret' => $secret]);

        $this->components->warn('Shown once. Add it to an authenticator app now.');
        $this->line("Secret: {$secret}");
        $this->line($google2fa->getQRCodeUrl((string) config('app.name'), 'DB Gate '.($person->email ?? $person->getKey()), $secret));

        return self::SUCCESS;
    }
}
