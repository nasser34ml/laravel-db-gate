<?php

namespace ThirtyFourML\DbGate\Recording;

use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Str;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Models\Call;
use Throwable;

/** Records every call. If the record cannot be written, the call does not go ahead. */
class Recorder
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $request
     */
    public function start(array $attributes, array $request): Call
    {
        return $this->orUnavailable(fn (): Call => Call::create([
            ...$attributes,
            'user_agent' => Str::limit($attributes['user_agent'] ?? '', 250) ?: null,
            'status' => 'started',
            'request' => $this->conceal($request),
        ]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $response
     */
    public function finish(Call $call, string $status, array $attributes = [], ?array $response = null): void
    {
        $this->orUnavailable(fn (): bool => $call->fill([
            ...$attributes,
            'status' => $status,
            'response' => $response === null ? null : $this->conceal($response),
        ])->save());
    }

    /** @return array<string, mixed>|null */
    public function reveal(?string $payload): ?array
    {
        return $payload === null ? null : json_decode($this->encrypter()->decryptString($payload), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{payloads: int, calls: int} */
    public function prune(): array
    {
        $payloads = Call::query()
            ->where('created_at', '<', now()->subDays((int) config('db-gate.recording.payload_days')))
            ->where(fn ($query) => $query->whereNotNull('request')->orWhereNotNull('response'))
            ->toBase()->update(['request' => null, 'response' => null]);

        $calls = Call::query()
            ->where('created_at', '<', now()->subDays((int) config('db-gate.recording.metadata_days')))
            ->toBase()->delete();

        return ['payloads' => $payloads, 'calls' => $calls];
    }

    /** @param  array<string, mixed>  $payload */
    private function conceal(array $payload): string
    {
        return $this->encrypter()->encryptString(json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
    }

    private function encrypter(): EncrypterContract
    {
        $key = config('db-gate.recording.key');

        return blank($key)
            ? app('encrypter')
            : new Encrypter(base64_decode(Str::after($key, 'base64:')), config('app.cipher'));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function orUnavailable(callable $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            logger()->critical('DB Gate could not record a call, so it was refused.', ['error' => $e::class]);

            throw new GateException('audit_unavailable', 'The call could not be recorded, so it was not answered. Try again later.', 503);
        }
    }
}
