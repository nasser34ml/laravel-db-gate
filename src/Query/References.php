<?php

namespace ThirtyFourML\DbGate\Query;

use Illuminate\Support\Facades\Cache;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Models\Investigation;

/**
 * Short handles that let an agent follow a row without ever seeing its id.
 * A path is [resource, key] followed by [relation, resource, key] for every hop.
 */
class References
{
    /** @var array<string, list<list<string>>> */
    private array $pending = [];

    /** @param  list<list<string>>  $path */
    public function issue(Investigation $investigation, array $path): string
    {
        $id = 'row_'.substr(hash_hmac('sha256', json_encode([$investigation->id, $path]), (string) config('app.key')), 0, 16);
        $this->pending[$this->key($investigation, $id)] = $path;

        return $id;
    }

    public function save(Investigation $investigation): void
    {
        if ($this->pending !== []) {
            Cache::putMany($this->pending, max(1, (int) now()->diffInSeconds($investigation->expires_at)));
            $this->pending = [];
        }
    }

    /** @return list<list<string>> */
    public function path(Investigation $investigation, mixed $id): array
    {
        return (is_string($id) ? Cache::get($this->key($investigation, $id)) : null)
            ?? throw new GateException('reference_unavailable', 'This row_ref is unknown or expired. Query the parent record again.');
    }

    private function key(Investigation $investigation, string $id): string
    {
        return "db-gate:ref:{$investigation->id}:{$id}";
    }
}
