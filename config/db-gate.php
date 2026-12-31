<?php

use ThirtyFourML\DbGate\Tenancy\SingleDatabaseResolver;
use ThirtyFourML\DbGate\TwoFactor\TotpVerifier;

return [

    // Master switch. Every route returns 404 while this is false.
    'enabled' => env('DB_GATE_ENABLED', false),

    'routes' => [
        'prefix' => env('DB_GATE_PREFIX', 'db-gate'),
        'domain' => env('DB_GATE_DOMAIN'),
        // Agent API and MCP: the Sanctum token check is always added to this list.
        'agent_middleware' => [],
        // Pages used by people: must start a session and require a login.
        'console_middleware' => ['web', 'auth'],
        // Turn this on if your app has no login page where /db-gate lives. It replaces "auth" above.
        'login' => env('DB_GATE_LOGIN', false),
        'login_guard' => env('DB_GATE_LOGIN_GUARD'), // null = the default guard
    ],

    /*
     | The masked views live in the SAME database as your tables. No second database is needed.
     | The reader is a MySQL user that may SELECT those views and nothing else.
     */
    'database' => [
        'connection' => env('DB_GATE_CONNECTION'), // null = the default connection
        'view_prefix' => 'dbg',                    // dbg_support_orders, dbg_engineer_orders ...
        'definer' => env('DB_GATE_VIEW_DEFINER'),  // null = the user that creates the views
        // For a local trial only: read through the app's own user. Raw SQL never uses this.
        'allow_app_user' => env('DB_GATE_ALLOW_APP_USER', false),
    ],

    // SingleDatabaseResolver, StanclTenantResolver, or your own TenantResolver.
    'tenant_resolver' => SingleDatabaseResolver::class,

    'profiles' => [
        // One record and the records that belong to it. Structured queries only.
        'support' => [
            'scope' => 'record',
            'sql' => false,
            'two_factor' => env('DB_GATE_2FA', true),
            'minutes' => 30,
            'reader' => ['username' => env('DB_GATE_READER_USERNAME'), 'password' => env('DB_GATE_READER_PASSWORD')],
            'limits' => ['rows' => 100, 'rows_total' => 500, 'per_minute' => 30, 'concurrent' => 2, 'seconds' => 5, 'bytes' => 262144, 'cell' => 4096],
        ],
        // Every row of one tenant, raw SELECT included. Give this to named people only.
        'engineer' => [
            'scope' => 'tenant',
            'sql' => true,
            'two_factor' => env('DB_GATE_2FA', true),
            'minutes' => 120,
            'reader' => [
                'username' => env('DB_GATE_ENGINEER_USERNAME', env('DB_GATE_READER_USERNAME')),
                'password' => env('DB_GATE_ENGINEER_PASSWORD', env('DB_GATE_READER_PASSWORD')),
            ],
            'limits' => ['rows' => 500, 'rows_total' => 10000, 'per_minute' => 60, 'concurrent' => 2, 'seconds' => 5, 'bytes' => 524288, 'cell' => 4096],
        ],
    ],

    'two_factor' => [
        // Must implement TwoFactorVerifier. TotpVerifier supports Fortify and Filament Breezy secrets.
        'verifier' => TotpVerifier::class,
        'attempts_per_minute' => 5,
    ],

    'recording' => [
        'connection' => env('DB_GATE_RECORD_CONNECTION'), // null = the default connection
        'key' => env('DB_GATE_RECORD_KEY'),               // null = APP_KEY. Format: base64:...
        'payload_days' => 14,                             // full request and masked response, encrypted
        'metadata_days' => 90,                            // who, when, what kind of query, row count
        'schedule_prune' => true,
    ],

    // Last safety net on returned text. It is a backup, not the main protection.
    'suppress' => [
        'email' => '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
        'jwt' => '/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*/',
        'private_key' => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
        // 'egypt_national_id' => '/\b[23]\d{13}\b/',
    ],

    // Classes implementing NamedInvestigation.
    'named' => [],

    /*
     | Only what is listed here exists for the agent. A column you do not list is not in the view.
     |
     | Rules:  'clear'     real value
     |         'partial'   needs 'mask': initial, last2, last4, email_domain or year
     |         'hidden'    a fixed label
     |         'internal'  used to join records, never shown
     | Allow:  'filter' (= != in null), 'range' (< > between), 'sort', 'group'
     */
    'resources' => [
        // 'orders' => [
        //     'table' => 'orders',
        //     'description' => 'Customer orders',
        //     'root' => true,                    // a support investigation may start here
        //     'soft_deletes' => true,
        //     'fields' => [
        //         'id' => 'internal',
        //         'status' => ['rule' => 'clear', 'allow' => ['filter', 'group'], 'values' => ['paid' => 'Money received']],
        //         'total' => 'clear',
        //         'created_at' => ['rule' => 'clear', 'allow' => ['range', 'sort']],
        //         'customer_email' => ['rule' => 'partial', 'mask' => 'initial'],
        //     ],
        //     'relations' => [
        //         'payments' => ['resource' => 'payments', 'local' => 'id', 'foreign' => 'order_id'],
        //     ],
        // ],
    ],
];
