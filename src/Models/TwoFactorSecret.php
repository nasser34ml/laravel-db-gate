<?php

namespace ThirtyFourML\DbGate\Models;

use Illuminate\Database\Eloquent\Model;

class TwoFactorSecret extends Model
{
    protected $table = 'db_gate_two_factor';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected $casts = ['secret' => 'encrypted'];

    public function getConnectionName(): ?string
    {
        return config('db-gate.recording.connection');
    }

    public static function for(Model $person): ?self
    {
        return self::query()->where('owner_type', $person->getMorphClass())->where('owner_id', (string) $person->getKey())->first();
    }
}
