<?php

/*
|--------------------------------------------------------------------------
| Import and export (CRM roadmap Phase 3)
|--------------------------------------------------------------------------
|
| Every long step runs as a chain of short jobs rather than one long one.
| That is not a style choice: the redis queue connection's `retry_after` is
| 90 seconds, so a job that runs longer is handed to a second worker while
| the first is still going. A chunk of a few hundred rows finishes in
| seconds, and each chunk records which lines it has done, so a retried
| chunk skips them instead of creating them twice.
|
*/

return [

    // Rows per job. Small enough to stay far below `retry_after`, large
    // enough that a 50,000-row file is a hundred jobs, not ten thousand.
    'chunk_rows' => (int) env('DATA_TRANSFER_CHUNK_ROWS', 500),

    // The queue every import and export job runs on. It MUST be listed in
    // config/horizon.php, or the jobs are never processed and never fail.
    'queue' => env('DATA_TRANSFER_QUEUE', 'data-transfer'),

    'import' => [
        // Keep in step with nginx's client_max_body_size
        // (docker/nginx/conf.d/app.conf), which must be a little larger.
        'max_file_kb' => (int) env('DATA_TRANSFER_IMPORT_MAX_KB', 20480),
        'max_rows' => (int) env('DATA_TRANSFER_IMPORT_MAX_ROWS', 50000),
        'max_columns' => 200,

        // An import nobody ran is deleted, file and all, after this long.
        'abandoned_after_days' => 7,
    ],

    'export' => [
        'max_rows' => (int) env('DATA_TRANSFER_EXPORT_MAX_ROWS', 100000),

        // How long a finished file can be downloaded. An export is a copy of
        // the tenant's data outside the product; the shorter it lives on the
        // server, the fewer places it is.
        'ttl_hours' => (int) env('DATA_TRANSFER_EXPORT_TTL_HOURS', 24),
    ],

    // A step whose row has not moved for this long is marked failed. Every
    // chunk touches the row, so silence this long means the chain died.
    'stuck_after_minutes' => 30,
];
