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
