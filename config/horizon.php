<?php

use Illuminate\Support\Str;

return [
    'domain' => env('HORIZON_DOMAIN', null),
    'path' => env('HORIZON_PATH', 'horizon'),
    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'),
    'middleware' => ['web'],
    'waits' => ['redis:default' => 60],
    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],
    'silenced' => [],
    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],
    'fast_termination' => false,
    'memory_limit' => 64,
    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            // `schema` is where ReconcileTenantFieldSchema runs. It MUST be
            // listed: a job dispatched to a queue no supervisor consumes is
            // never processed and never fails — the definition sits on
            // `pending` for ever while the health check reports a degradation
            // with no cause. Adding a queue also needs
            // `docker compose restart horizon`, which reads this once at boot.
            //
            // `data-transfer` carries imports and exports: chains of short
            // jobs, listed LAST so that under load a chat reply or a schema
            // change is not waiting behind somebody's 50,000-row spreadsheet.
            //
            // `platform` delivers the outbox to the customer platform (root
            // docs/29 §5.3). Missing here, a webhook waits for the scheduled
            // platform:deliver-outbox instead of going out at once.
            'queue' => ['default', 'message_processing', 'notifications', 'schema', 'platform', 'data-transfer'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 5,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 60,
            'nice' => 0,
        ],
    ],
    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],
        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
        ],
    ],
];
