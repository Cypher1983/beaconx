<?php

return [
    /*
    |--------------------------------------------------------------------------
    | WatchTowerX Hub Configuration
    |--------------------------------------------------------------------------
    |
    | Configure your WatchTowerX hub connection details here.
    |
    */

    'hub_url' => env('WATCHTOWER_HUB_URL'),
    'token'   => env('WATCHTOWER_API_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Hub SSL Certificate Verification
    |--------------------------------------------------------------------------
    |
    | When true (the default), the hub's TLS certificate is verified when
    | transmitting, so the API token cannot be intercepted by a
    | man-in-the-middle. Give the hub a trusted certificate (e.g. a free one
    | from Let's Encrypt) rather than turning this off. Set it to false only
    | for a hub with a self-signed certificate on a network you trust.
    |
    */

    'verify_ssl' => env('WATCHTOWER_VERIFY_SSL', true),

    /*
    |--------------------------------------------------------------------------
    | Insecure Hub URL
    |--------------------------------------------------------------------------
    |
    | BeaconX refuses to transmit when the hub URL does not start with
    | https://, because the API token would be sent in cleartext. Set this
    | to true only for a hub you reach over a trusted network.
    |
    */

    'allow_insecure_hub' => (bool) env('WATCHTOWER_ALLOW_INSECURE_HUB', false),

    /*
    |--------------------------------------------------------------------------
    | Elevated Database Connection (Optional)
    |--------------------------------------------------------------------------
    |
    | Specify an alternative database connection with elevated privileges
    | for monitoring advanced database metrics like lock counts.
    |
    | This allows BeaconX to query performance_schema and other monitoring
    | tables that may require elevated database user permissions.
    |
    | Leave null or blank to use the default database connection.
    | Example: 'system_db_connection' => 'mysql_monitor'
    |
    | See README.md for step-by-step setup instructions.
    |
    */

    'system_db_connection' => env('DB_MONITOR_CONNECTION', null),

    /*
    |--------------------------------------------------------------------------
    | Database Query Timeout
    |--------------------------------------------------------------------------
    |
    | Maximum seconds BeaconX waits to connect to the database and for each
    | monitoring query. BeaconX uses its own copy of the connection with
    | these timeouts, so the application's connections are not affected.
    |
    */

    'query_timeout' => (int) env('WATCHTOWER_DB_TIMEOUT', 5),

    /*
    |--------------------------------------------------------------------------
    | Transmit Retries
    |--------------------------------------------------------------------------
    |
    | How many times beacon:transmit tries again when the hub cannot be
    | reached or answers with a server error (5xx) or 429, waiting 1 second,
    | then 2, and so on. Other responses (e.g. 401, 422) are not retried.
    | Set to 0 to send once.
    |
    */

    'retries' => (int) env('WATCHTOWER_RETRIES', 2),

    /*
    |--------------------------------------------------------------------------
    | Disk Path
    |--------------------------------------------------------------------------
    |
    | A path on the disk whose usage is reported as system.disk. Defaults to
    | the application's own directory, so in a container BeaconX measures the
    | volume the application lives on rather than the container's root.
    | Set it to measure another disk, e.g. where uploads are stored.
    |
    */

    'disk_path' => env('WATCHTOWER_DISK_PATH'),

    /*
    |--------------------------------------------------------------------------
    | Cron Status Directory
    |--------------------------------------------------------------------------
    |
    | Where vendor/bin/beaconx-cron writes a status file for each cron job it
    | wraps, and where BeaconX reads them to report the jobs as `cron`.
    | Defaults to storage/beaconx/cron, the wrapper's own default. The
    | wrapper reads the same WATCHTOWER_CRON_DIR from the environment, so
    | set it for both if you change it.
    |
    */

    'cron_dir' => env('WATCHTOWER_CRON_DIR'),

    /*
    |--------------------------------------------------------------------------
    | Composer Lock File
    |--------------------------------------------------------------------------
    |
    | The composer.lock whose production packages are reported as composer,
    | for the hub to check against security advisories. Defaults to the
    | application's own (base_path('composer.lock')).
    |
    */

    'composer_lock' => env('WATCHTOWER_COMPOSER_LOCK'),

    /*
    |--------------------------------------------------------------------------
    | npm Lock File
    |--------------------------------------------------------------------------
    |
    | The package-lock.json whose production packages are reported as npm,
    | for the hub to check against security advisories. Defaults to the
    | application's own (base_path('package-lock.json')).
    |
    */

    'npm_lock' => env('WATCHTOWER_NPM_LOCK'),

    /*
    |--------------------------------------------------------------------------
    | Expected Cron Schedules
    |--------------------------------------------------------------------------
    |
    | The schedule of each job wrapped with beaconx-cron, by the name given
    | to the wrapper, so BeaconX can report a job as overdue when it misses
    | a run. Copy the schedule from the crontab. A job listed here is
    | reported even before it first runs (as overdue).
    |
    | 'grace' is how many minutes late a run may start (default 5), and
    | 'timezone' the timezone the crontab runs in (default app.timezone).
    |
    | 'cron_jobs' => [
    |     'backup' => '0 2 * * *',
    |     'reports' => ['schedule' => '*\/15 * * * *', 'grace' => 10, 'timezone' => 'Africa/Johannesburg'],
    | ],
    |
    */

    'cron_jobs' => [],

    /*
    |--------------------------------------------------------------------------
    | Warning Log Throttle
    |--------------------------------------------------------------------------
    |
    | Minutes before the same BeaconX warning is logged again. Stops a metric
    | that fails on every run (e.g. missing privileges) from flooding the
    | application log. Uses the application cache; set to 0 to log every time.
    |
    */

    'log_throttle_minutes' => (int) env('WATCHTOWER_LOG_THROTTLE', 60),

    /*
    |--------------------------------------------------------------------------
    | Heavy Metrics Cache TTL
    |--------------------------------------------------------------------------
    |
    | Minutes to cache metrics that scan the whole schema (largest tables,
    | fragmentation, unused indexes, database size, ...) instead of running
    | them every minute. Uses the application cache; set to 0 to disable.
    |
    */

    'heavy_metrics_ttl' => (int) env('WATCHTOWER_HEAVY_METRICS_TTL', 15),

    /*
    |--------------------------------------------------------------------------
    | Count OS Updates with dnf
    |--------------------------------------------------------------------------
    |
    | Ubuntu's pending update counts are read from a file. On dnf systems
    | (RHEL, AlmaLinux, Rocky, CloudLinux 8+) nothing keeps them, so they
    | come from `dnf --cacheonly check-update`, which takes a few seconds:
    | off unless enabled, and then run at most every 6 hours (application
    | cache). It reads the metadata the system's dnf-makecache timer keeps.
    |
    */

    'check_os_updates' => (bool) env('WATCHTOWER_CHECK_OS_UPDATES', false),

    /*
    |--------------------------------------------------------------------------
    | Report SSH Server Settings
    |--------------------------------------------------------------------------
    |
    | Reads /etc/ssh/sshd_config (and the files it includes) for whether root
    | may log in, whether passwords are accepted, and the port, reported as
    | security.ssh. Off unless enabled: it reads the server's own
    | configuration, which not every host wants an application to report.
    |
    */

    'check_ssh' => (bool) env('WATCHTOWER_CHECK_SSH', false),
];
