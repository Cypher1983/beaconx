<?php

use WatchTowerX\BeaconX\Metrics\Security\ExposedFiles;

it('reports no SSL expiry for plain HTTP or a missing host', function (?string $url) {
    config(['app.url' => $url]);

    expect(metric('security.ssl_expiry'))->toBeNull();
})->with(['http://example.com', '', null]);

it('reports no SSL expiry when the host cannot be reached', function () {
    config(['app.url' => 'https://127.0.0.1:1']);

    expect(metric('security.ssl_expiry'))->toBeNull();
});

it('reports file permissions for the critical paths', function () {
    $permissions = metric('security.file_permissions');

    expect(array_keys($permissions))->toBe(['.env', 'storage', 'bootstrap/cache'])
        ->and($permissions['storage'])->toBe([
            'exists' => true,
            'writable' => is_writable(storage_path()),
            'readable' => is_readable(storage_path()),
        ]);
});

it('reports a missing path as not existing', function () {
    $env = base_path('.env');
    $backup = file_exists($env) ? file_get_contents($env) : null;
    @unlink($env);

    try {
        expect(metric('security.file_permissions')['.env'])->toBe(['exists' => false]);
    } finally {
        if ($backup !== null) {
            file_put_contents($env, $backup);
        }
    }
});

it('reports maintenance mode', function () {
    expect(metric('security.maintenance_mode'))->toBeFalse();

    $this->app->maintenanceMode()->activate([]);

    try {
        expect(metric('security.maintenance_mode'))->toBeTrue();
    } finally {
        $this->app->maintenanceMode()->deactivate();
    }
});

it('reports the PHP settings that weaken an application', function () {
    $config = metric('security.php_config');

    expect(array_keys($config))->toBe(['sapi', 'expose_php', 'display_errors', 'allow_url_include', 'allow_url_fopen', 'open_basedir'])
        ->and($config['sapi'])->toBe(PHP_SAPI)
        ->and($config['allow_url_include'])->toBe(filter_var(ini_get('allow_url_include'), FILTER_VALIDATE_BOOLEAN))
        ->and($config['open_basedir'])->toBe(ini_get('open_basedir') !== '');
});

it('follows a php.ini switch changed at runtime', function () {
    $before = ini_get('display_errors');

    try {
        ini_set('display_errors', '0');
        expect(metric('security.php_config')['display_errors'])->toBeFalse();

        ini_set('display_errors', 'stderr');
        expect(metric('security.php_config')['display_errors'])->toBeTrue();
    } finally {
        ini_set('display_errors', $before);
    }
});

it('reads php.ini switches as booleans', function (string|false $value, ?bool $expected) {
    expect(\WatchTowerX\BeaconX\Metrics\SecurityMetrics::iniSwitch($value))->toBe($expected);
})->with([
    'one' => ['1', true],
    'On' => ['On', true],
    'yes' => ['yes', true],
    'stderr' => ['stderr', true],
    'stdout' => ['STDOUT', true],
    'empty' => ['', false],
    'zero' => ['0', false],
    'Off' => ['Off', false],
    'no such setting' => [false, null],
]);

it('reports how Laravel sets the session cookie', function () {
    config([
        'session.driver' => 'database',
        'session.secure' => true,
        'session.http_only' => true,
        'session.same_site' => 'Lax',
        'session.encrypt' => false,
        'session.lifetime' => '120',
        'session.expire_on_close' => false,
    ]);

    expect(metric('security.session_config'))->toBe([
        'driver' => 'database',
        'secure' => true,
        'http_only' => true,
        'same_site' => 'lax',
        'encrypt' => false,
        'lifetime' => 120,
        'expire_on_close' => false,
    ]);
});

it('reports an unset secure flag and same-site policy as null', function () {
    config(['session.secure' => null, 'session.same_site' => null, 'session.http_only' => false]);

    expect(metric('security.session_config'))
        ->secure->toBeNull()
        ->same_site->toBeNull()
        ->http_only->toBeFalse();
});

it('reports whether .env is readable by every user', function () {
    $exposed = metric('security.exposed_files');
    $mode = ExposedFiles::mode(base_path('.env'));

    expect($exposed['env_mode'])->toBe($mode)
        ->and($exposed['env_world_readable'])->toBe(ExposedFiles::worldReadable($mode));
});

it('reports risky files in the public directory', function () {
    $file = public_path('backup.sql');
    @mkdir(public_path(), 0o777, true);
    file_put_contents($file, '');

    try {
        expect(metric('security.exposed_files')['public_files'])->toContain('backup.sql');
    } finally {
        unlink($file);
    }
});

it('reports the listening ports, or null on Windows', function () {
    $ports = metric('security.listening_ports');

    if (PHP_OS_FAMILY === 'Windows') {
        expect($ports)->toBeNull();

        return;
    }

    // Sockets come and go on a CI runner, so only the shape is fixed
    expect($ports)->toBeArray()
        ->each(fn ($port) => $port->toHaveKeys(['address', 'port']));
});

it('reports no SSH settings unless enabled', function () {
    config(['beacon.check_ssh' => false]);

    expect(metric('security.ssh'))->toBeNull();
});

it('reports the SSH settings when enabled', function () {
    config(['beacon.check_ssh' => true]);

    $expected = PHP_OS_FAMILY === 'Windows' ? null : \WatchTowerX\BeaconX\Metrics\System\SshdConfig::readUnder();

    expect(metric('security.ssh'))->toBe($expected);
});
