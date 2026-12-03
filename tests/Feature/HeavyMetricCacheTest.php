<?php

use Illuminate\Support\Facades\Cache;

// Schema-wide metrics are cached under a key that includes the monitoring
// connection and the app database, so each tenant database gets its own entry.
function heavyMetricKey(string $metric): string
{
    return 'beaconx:metric:' . $metric . ':' . md5('testing|' . config('database.connections.testing.database'));
}

it('serves schema-wide metrics from the cache', function () {
    Cache::put(heavyMetricKey('size_mb'), 123.45, 60);
    Cache::put(heavyMetricKey('largest_tables'), [['table' => 'users', 'size_mb' => 1.5]], 60);

    $health = metric('database');

    expect($health['size_mb'])->toBe(123.45)
        ->and($health['largest_tables'])->toBe([['table' => 'users', 'size_mb' => 1.5]]);
});

it('does not cache unsupported (null) results', function () {
    metric('database');

    expect(Cache::has(heavyMetricKey('size_mb')))->toBeFalse()
        ->and(Cache::has(heavyMetricKey('unused_indexes')))->toBeFalse();
});

it('keeps a separate cache entry per database', function () {
    Cache::put(heavyMetricKey('size_mb'), 123.45, 60);

    $other = sys_get_temp_dir() . '/beaconx-tenant-' . getmypid() . '.sqlite';
    touch($other);
    config(['database.connections.testing.database' => $other]);

    expect(metric('database')['size_mb'])->toBeNull();
});

it('bypasses the cache when the TTL is 0', function () {
    Cache::put(heavyMetricKey('size_mb'), 123.45, 60);
    config(['beacon.heavy_metrics_ttl' => 0]);

    expect(metric('database')['size_mb'])->toBeNull();
});
