<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 330),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    /*
    | Phase 8.7 (D8.7-020): the longest --timeout of any worker. queue:health-check alerts when the
    | database connection's retry_after is not above it (a running job would be handed out twice).
    */
    'worker_max_timeout' => (int) env('QUEUE_WORKER_MAX_TIMEOUT', 300),

    /*
    | Phase 8.9 (P89-OPS-002/007): the queue list of every shipped worker (docker-compose.yml, checked
    | by QueueTopologyTest). Workers record a heartbeat; with expect_processes on (the compose stack
    | and production), queue health reports a worker silent for 5 minutes and a scheduler that never
    | reported. Off where no worker or scheduler runs (development, tests).
    */
    'workers' => [
        'communications,default',
        'security,billing,notifications,default',
        'automation,default',
        'documents,intelligence,integrations,exports,default',
    ],

    'expect_processes' => (bool) env('QUEUE_EXPECT_PROCESSES', false),

    /*
    | Where the scheduler or the queue worker stands still, the next panel page somebody opens sends the
    | client's reminders after it has been shown (App\Services\Notices\LateReminders). Off in tests.
    */
    'late_reminders' => (bool) env('RUN_LATE_REMINDERS', true),

    // Phase 8.7 (D8.7-021): bearer token an external monitor presents to GET /health/queue. Empty
    // = only signed-in platform administrators can read it.
    'health_token' => env('QUEUE_HEALTH_TOKEN'),

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
        // Phase 8.7 (D8.7-012): failed jobs are kept 30 days, then pruned daily (queue:prune-failed).
        'retention_hours' => (int) env('QUEUE_FAILED_RETENTION_HOURS', 720),
    ],

];
