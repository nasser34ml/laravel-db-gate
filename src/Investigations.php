<?php

namespace ThirtyFourML\DbGate;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Models\Investigation;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Recording\Recorder;
use ThirtyFourML\DbGate\Tenancy\TenantResolver;
use ThirtyFourML\DbGate\TwoFactor\TwoFactorVerifier;

/** Opens and closes investigations. Only a person can do this; no agent route reaches it. */
class Investigations
{
    public const ABILITY = 'db-gate';

    public function __construct(
        private readonly Policy $policy,
        private readonly TenantResolver $tenants,
        private readonly TwoFactorVerifier $twoFactor,
        private readonly Recorder $recorder,
    ) {}

    public function open(
        Authenticatable&Model $person,
        PersonalAccessToken $token,
        InvestigationRequest $request,
        string $purpose,
        ?string $code = null,
        ?string $reference = null,
    ): Investigation {
        $call = $this->recorder->start([
            'token_id' => (string) $token->getKey(), 'owner_type' => $person->getMorphClass(), 'owner_id' => (string) $person->getKey(),
            'profile' => mb_substr($request->profile, 0, 40), 'tenant' => $request->tenant, 'transport' => 'person', 'operation' => 'open', 'ip' => request()->ip(),
        ], ['resource' => $request->resource, 'key' => $request->key, 'purpose' => $purpose, 'reference' => $reference]);

        try {
            $this->check($person, $token, $request, $purpose, $code);
        } catch (GateException $e) {
            $this->recorder->finish($call, 'refused', ['reason' => $e->reason]);
            throw $e;
        }

        $investigation = Investigation::create([
            'token_id' => (string) $token->getKey(),
            'owner_type' => $person->getMorphClass(),
            'owner_id' => (string) $person->getKey(),
            'profile' => $request->profile,
            'tenant' => $request->tenant,
            'resource' => $request->resource,
            'resource_key' => $request->key,
            'policy_version' => $this->policy->version($request->profile),
            'purpose' => $purpose,
            'reference' => $reference,
            'expires_at' => now()->addMinutes((int) $this->policy->profile($request->profile)['minutes']),
        ]);
        $this->recorder->finish($call, 'ok', ['investigation_id' => $investigation->id]);

        return $investigation;
    }

    public function revoke(Investigation $investigation): void
    {
        $investigation->update(['revoked_at' => $investigation->revoked_at ?? now()]);
    }

    /** The token must carry the exact ability. A normal app token with "*" is not enough. */
    public static function isAgentToken(PersonalAccessToken $token): bool
    {
        return in_array(self::ABILITY, $token->abilities ?? [], true)
            && ($token->expires_at === null || $token->expires_at->isFuture());
    }

    private function check(Authenticatable&Model $person, PersonalAccessToken $token, InvestigationRequest $request, string $purpose, ?string $code): void
    {
        $profile = $this->policy->profile($request->profile);

        if (! self::isAgentToken($token) || $token->tokenable_type !== $person->getMorphClass() || (string) $token->tokenable_id !== (string) $person->getKey()) {
            throw new GateException('invalid_token', 'Choose one of your own active agent tokens.', 403);
        }
        if (mb_strlen(trim($purpose)) < 10) {
            throw new GateException('invalid_request', 'Explain the purpose in at least 10 characters.');
        }
        if ($profile['scope'] === 'record') {
            if ($request->resource === null || blank($request->key) || ! $this->policy->resource($request->profile, $request->resource)->root) {
                throw new GateException('invalid_request', 'This profile needs a starting record: a root resource and its key.');
            }
        } elseif ($request->resource !== null || $request->key !== null) {
            throw new GateException('invalid_request', 'This profile covers a whole tenant, so do not choose a record.');
        }

        $this->tenants->connection($request->tenant); // refuses a tenant that does not exist

        if (! Gate::forUser($person)->allows('db-gate.open', [$request])) {
            throw new GateException('not_allowed', 'You may not open this investigation.', 403);
        }

        if (filter_var($profile['two_factor'] ?? true, FILTER_VALIDATE_BOOL)) {
            $this->checkCode($person, (string) $code);
        }
    }

    private function checkCode(Authenticatable&Model $person, string $code): void
    {
        $limiter = 'db-gate:2fa:'.$person->getMorphClass().':'.$person->getKey();

        if (! RateLimiter::attempt($limiter, (int) config('db-gate.two_factor.attempts_per_minute'), fn (): bool => true)) {
            throw new GateException('two_factor_locked', 'Too many attempts. Wait a minute and try again.', 429);
        }
        if (! $this->twoFactor->isEnrolled($person)) {
            throw new GateException('two_factor_not_set_up', 'Turn on two-factor authentication for your account first.', 403);
        }
        if (! $this->twoFactor->verify($person, $code)) {
            throw new GateException('two_factor_failed', 'That code is wrong, expired or already used.', 403);
        }

        RateLimiter::clear($limiter);
    }
}
