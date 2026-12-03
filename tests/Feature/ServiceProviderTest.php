<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use WatchTowerX\BeaconX\BeaconServiceProvider;

it('merges the default beacon config', function () {
    expect(config('beacon'))->toHaveKeys([
        'hub_url', 'token', 'verify_ssl', 'system_db_connection',
        'query_timeout', 'log_throttle_minutes', 'heavy_metrics_ttl',
    ])
        ->and(config('beacon.query_timeout'))->toBe(5)
        ->and(config('beacon.log_throttle_minutes'))->toBe(60)
        ->and(config('beacon.heavy_metrics_ttl'))->toBe(15)
        ->and(config('beacon.verify_ssl'))->toBeFalse();
});

it('registers the beacon:transmit command', function () {
    expect(Artisan::all())->toHaveKey('beacon:transmit');
});

it('publishes the config under the beacon-config tag', function () {
    $paths = ServiceProvider::pathsToPublish(BeaconServiceProvider::class, 'beacon-config');

    expect($paths)->toHaveCount(1)
        ->and(array_values($paths)[0])->toBe(config_path('beacon.php'))
        ->and(file_exists(array_keys($paths)[0]))->toBeTrue();
});
