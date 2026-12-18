<?php

use WatchTowerX\BeaconX\Beacon;

// The WatchTowerX hub consumes this payload. These assertions pin its shape:
// keys may be added, but existing keys must keep their name and type.

it('emits the payload shape the hub expects', function () {
    config(['app.env' => 'staging', 'app.debug' => true, 'queue.default' => 'database']);

    $payload = (new Beacon())->emit();

    expect(array_keys($payload))->toBe([
        'identity', 'meta', 'system', 'workload', 'database', 'cache',
        'performance', 'security', 'logs', 'sessions', 'cron', 'runtime', 'composer', 'npm',
    ]);

    expect($payload['identity'])->toBe('BeaconX Tests');

    // meta
    expect(array_keys($payload['meta']))->toBe(['collected_at', 'beaconx_version', 'hostname', 'environment', 'collection_ms'])
        ->and($payload['meta']['collected_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/')
        ->and($payload['meta']['beaconx_version'])->toBeIn([null, Beacon::version()])
        ->and($payload['meta']['hostname'])->toBe(gethostname())
        ->and($payload['meta']['environment'])->toBe('staging')
        ->and($payload['meta']['collection_ms'])->toBeInt()->toBeGreaterThanOrEqual(0);

    // system
    expect(array_keys($payload['system']))->toBe(['disk', 'ram', 'cpu', 'network', 'disk_io', 'uptime', 'load_avg', 'cpu_cores', 'ram_total_mb', 'disk_total_gb', 'updates'])
        ->and($payload['system']['disk'])->toBeNumeric()
        ->and($payload['system']['ram'])->toBeNumeric()
        ->and($payload['system']['cpu'])->toBeFloat()
        ->and(array_keys($payload['system']['network']))->toBe(['rx', 'tx', 'interfaces'])
        ->and(array_keys($payload['system']['disk_io']))->toBe(['reads', 'writes', 'devices'])
        ->and($payload['system']['uptime'])->toBeInt()
        ->and(array_keys($payload['system']['load_avg']))->toBe(['1m', '5m', '15m'])
        ->and($payload['system']['cpu_cores'])->toBeInt()->toBeGreaterThan(0)
        ->and($payload['system']['ram_total_mb'])->toBeInt()->toBeGreaterThan(0)
        ->and($payload['system']['disk_total_gb'])->toBeFloat()->toBeGreaterThan(0)
        ->and(array_keys($payload['system']['updates']))->toBe(['reboot_required', 'pending', 'security', 'checked_at']);

    // workload
    expect(array_keys($payload['workload']))->toBe(['queue_driver', 'failed_jobs', 'pending_jobs', 'processed_today'])
        ->and($payload['workload']['queue_driver'])->toBe('database');

    // database (healthy SQLite)
    expect($payload['database']['status'])->toBe('healthy')
        ->and($payload['database']['driver'])->toBe('sqlite')
        ->and($payload['database'])->toHaveCount(40)
        ->and($payload['database']['server_version'])->toMatch('/^3\.\d+/');

    // cache
    expect(array_keys($payload['cache']))->toBe(['driver', 'size', 'hits', 'misses', 'server_version']);

    // performance
    expect(array_keys($payload['performance']))->toBe(['avg_response_time'])
        ->and($payload['performance']['avg_response_time'])->toBeNumeric();

    // security
    expect(array_keys($payload['security']))->toBe(['ssl_expiry', 'file_permissions', 'debug_mode', 'maintenance_mode', 'php_config', 'session_config', 'exposed_files', 'listening_ports', 'ssh'])
        ->and($payload['security']['debug_mode'])->toBeTrue()
        ->and($payload['security']['maintenance_mode'])->toBeFalse()
        ->and(array_keys($payload['security']['php_config']))->toBe(['sapi', 'expose_php', 'display_errors', 'allow_url_include', 'allow_url_fopen', 'open_basedir'])
        ->and(array_keys($payload['security']['session_config']))->toBe(['driver', 'secure', 'http_only', 'same_site', 'encrypt', 'lifetime', 'expire_on_close'])
        ->and(array_keys($payload['security']['exposed_files']))->toBe(['env_mode', 'env_world_readable', 'public_files'])
        ->and($payload['security']['exposed_files']['public_files'])->toBeArray()
        // A list of {address, port} on Linux, null on Windows
        ->and(PHP_OS_FAMILY === 'Windows' ? $payload['security']['listening_ports'] === null : is_array($payload['security']['listening_ports']))->toBeTrue()
        // Off unless WATCHTOWER_CHECK_SSH is set
        ->and($payload['security']['ssh'])->toBeNull();

    // logs, sessions
    expect($payload['logs'])->toBeArray()
        ->and(array_keys($payload['sessions']))->toBe(['active'])
        ->and($payload['sessions']['active'])->toBeInt();

    // cron
    expect(array_keys($payload['cron']))->toBe(['jobs', 'runs'])
        ->and($payload['cron']['jobs'])->toBeArray()
        ->and($payload['cron']['runs'])->toBeArray();

    // runtime
    expect(array_keys($payload['runtime']))->toBe(['php', 'laravel', 'os', 'os_name', 'os_version', 'kernel'])
        ->and($payload['runtime']['php'])->toBe(PHP_VERSION)
        ->and($payload['runtime']['laravel'])->toBe(app()->version())
        ->and($payload['runtime']['os'])->toBe(PHP_OS_FAMILY)
        ->and($payload['runtime']['os_name'])->toBeString()
        ->and($payload['runtime']['kernel'])->toBe(php_uname('r'));

    // composer
    expect(array_keys($payload['composer']))->toBe(['content_hash', 'packages']);

    // npm
    expect(array_keys($payload['npm']))->toBe(['content_hash', 'packages']);

    expect(json_encode($payload))->not->toBeFalse();
});
