<?php

namespace ThirtyFourML\DbGate\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** A person's time-limited permission for one agent token to read one record, or one tenant. */
class Investigation extends Model
{
    use HasUlids;

    protected $table = 'db_gate_investigations';

    protected $guarded = [];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'rows_used' => 'integer'];

    public function getConnectionName(): ?string
    {
        return config('db-gate.recording.connection');
    }

    /** @return MorphTo<Model, $this> */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /** @param  Builder<Investigation>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at !== null && $this->expires_at->isFuture();
    }
}
