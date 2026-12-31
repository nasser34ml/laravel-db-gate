<?php

namespace ThirtyFourML\DbGate\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One recorded call. "request" and "response" are encrypted; read them with Recorder::reveal(). */
class Call extends Model
{
    use HasUlids;

    protected $table = 'db_gate_calls';

    protected $guarded = [];

    protected $hidden = ['request', 'response'];

    protected $casts = ['resources' => 'array'];

    public function getConnectionName(): ?string
    {
        return config('db-gate.recording.connection');
    }
}
