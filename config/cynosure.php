<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enable Cynosure
    |--------------------------------------------------------------------------
    |
    | When this is false, workers record nothing and the dashboard is not
    | available.
    |
    */

    'enabled' => env('CYNOSURE_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Dashboard Path
    |--------------------------------------------------------------------------
    |
    | The address of the dashboard, and the names of the route middleware that
    | run before it. Add "auth" to send guests to your login page.
    |
    */

    'path' => env('CYNOSURE_PATH', 'cynosure'),

    'middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Abilities
    |--------------------------------------------------------------------------
    |
    | The Guard abilities that decide who may open the dashboard, and who may
    | pause queues, restart workers and retry or delete failed jobs. Nobody has
    | access until your application defines them.
    |
    */

    'abilities' => [
        'view' => 'viewQueueMonitor',
        'manage' => 'manageQueueMonitor',
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | The queue connections to monitor, for example ['database', 'redis'].
    | Leave it null to monitor the default connection of your queue.
    |
    */

    'connections' => null,

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | The database connection for the cynosure tables. Null uses your default.
    |
    */

    'database' => env('CYNOSURE_DATABASE', null),

    /*
    |--------------------------------------------------------------------------
    | Job History
    |--------------------------------------------------------------------------
    |
    | Each worker keeps at most this many finished jobs per minute, so that a
    | busy queue does not fill your database. Failed jobs are always kept, and
    | the charts always count every job.
    |
    */

    'history' => [
        'per_minute' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | How many hours each kind of data is kept. Older data is deleted by the
    | cynosure:prune command.
    |
    */

    'retention' => [
        'finished' => 24,
        'failed' => 168,
        'minutes' => 48,
        'hours' => 2160,
        'backlog' => 720,
        'alerts' => 720,
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts
    |--------------------------------------------------------------------------
    |
    | The cynosure:check command looks for these problems. It sends an email to
    | the addresses in "mail" and a message to the addresses in "webhooks",
    | such as an incoming webhook of Slack or Discord. Set a rule to null to
    | turn it off, or use "queues" to give one queue its own rules.
    |
    | wait_time: seconds the next job has been waiting
    | waiting_jobs: number of jobs that are ready to run
    | failed_jobs: failed jobs within "failed_minutes"
    | without_worker: seconds a job has been waiting while no worker runs
    | stalled_worker: a worker runs a job for longer than its lease
    |
    */

    'alerts' => [
        'mail' => array_filter(explode(',', (string) env('CYNOSURE_ALERT_MAIL', ''))),

        'webhooks' => array_filter(explode(',', (string) env('CYNOSURE_ALERT_WEBHOOK', ''))),

        'remind_after' => 60,

        'rules' => [
            'wait_time' => 300,
            'waiting_jobs' => null,
            'failed_jobs' => 10,
            'failed_minutes' => 5,
            'without_worker' => 60,
            'stalled_worker' => true,
        ],

        'queues' => [],
    ],

];
