<?php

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
