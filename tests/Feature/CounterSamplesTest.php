<?php

use Illuminate\Support\Facades\Cache;
use WatchTowerX\BeaconX\Database\CounterSamples;
use WatchTowerX\BeaconX\Database\MonitorConnections;

function counterSamples(): CounterSamples
{
    return new CounterSamples(new MonitorConnections());
}

it('reports null for the first reading', function () {
    expect(counterSamples()->sinceLast('deadlocks', 40))->toBeNull();
});

it('reports the growth since the previous reading', function () {
    counterSamples()->sinceLast('deadlocks', 40);

    expect(counterSamples()->sinceLast('deadlocks', 43))->toBe(3)
        ->and(counterSamples()->sinceLast('deadlocks', 43))->toBe(0);
});

it('reports the whole value after a server restart', function () {
    counterSamples()->sinceLast('deadlocks', 40);

    expect(counterSamples()->sinceLast('deadlocks', 2))->toBe(2);
});

it('keeps the baseline when a reading fails', function () {
    counterSamples()->sinceLast('deadlocks', 40);

    expect(counterSamples()->sinceLast('deadlocks', null))->toBeNull()
        ->and(counterSamples()->sinceLast('deadlocks', 45))->toBe(5);
});

it('reports the average rate per second', function () {
    counterSamples()->perSecond('batches', 1000);
    $this->travel(60)->seconds();

    expect(counterSamples()->perSecond('batches', 1600))->toBe(10);
});

it('reports no rate after a server restart', function () {
    counterSamples()->perSecond('batches', 1000);
    $this->travel(60)->seconds();

    expect(counterSamples()->perSecond('batches', 50))->toBeNull();
});

it('keeps a separate baseline per metric and per database', function () {
    counterSamples()->sinceLast('deadlocks', 40);

    $other = sys_get_temp_dir() . '/beaconx-tenant-' . getmypid() . '.sqlite';
    touch($other);
    config(['database.connections.testing.database' => $other]);

    expect(counterSamples()->sinceLast('slow_queries', 7))->toBeNull()
        ->and(counterSamples()->sinceLast('deadlocks', 41))->toBeNull();
});

it('reports null when the cache is unavailable', function () {
    Cache::shouldReceive('get')->andThrow(new RuntimeException('cache down'));

    expect(counterSamples()->sinceLast('deadlocks', 40))->toBeNull();
});
