<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

// A broken default database makes the workload metric fail with one known warning
beforeEach(function () {
    config([
        'database.connections.broken' => ['driver' => 'sqlite', 'database' => sys_get_temp_dir() . '/beaconx-missing-' . uniqid() . '.sqlite', 'prefix' => ''],
        'database.default' => 'broken',
    ]);
    Log::spy();
});

function workloadWarnings(): int
{
    $count = 0;
    Log::shouldHaveReceived('warning')->withArgs(function ($message, $context) use (&$count) {
        if ($message === 'BeaconX: Failed to get workload stats') {
            $count++;
        }

        return true;
    });

    return $count;
}

it('logs a repeated failure once per throttle window', function () {
    metric('workload');
    metric('workload');
    metric('workload');

    expect(workloadWarnings())->toBe(1);
});

it('includes the error message in the log context', function () {
    metric('workload');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($message, $context) => $message === 'BeaconX: Failed to get workload stats'
            && is_string($context['error'] ?? null) && $context['error'] !== '');
});

it('logs every failure when throttling is disabled', function () {
    config(['beacon.log_throttle_minutes' => 0]);

    metric('workload');
    metric('workload');

    expect(workloadWarnings())->toBe(2);
});

it('logs unthrottled when the cache is unavailable', function () {
    Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));

    metric('workload');
    metric('workload');

    expect(workloadWarnings())->toBe(2);
});
