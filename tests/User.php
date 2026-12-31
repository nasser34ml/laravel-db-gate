<?php

namespace ThirtyFourML\DbGate\Tests;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    protected $guarded = [];

    public $timestamps = false;
}
