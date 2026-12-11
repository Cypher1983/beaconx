<?php

use WatchTowerX\BeaconX\Metrics\ComposerMetrics;

beforeEach(function () {
    $this->lockPath = sys_get_temp_dir() . '/beaconx-composer-' . uniqid() . '.lock';
    config(['beacon.composer_lock' => $this->lockPath, 'cache.default' => 'array']);

    $this->writeLock = fn (string $hash) => file_put_contents($this->lockPath, json_encode([
        'content-hash' => $hash,
        'packages' => [['name' => 'laravel/framework', 'version' => 'v12.75.0']],
    ]));
});

afterEach(function () {
    @unlink($this->lockPath);
});

it('sends the package list until the hub has accepted it', function () {
    ($this->writeLock)(str_repeat('a', 32));

    expect(metric('composer'))->toBe([
        'content_hash' => str_repeat('a', 32),
        'packages' => [['name' => 'laravel/framework', 'version' => 'v12.75.0']],
    ]);

    ComposerMetrics::markSent(str_repeat('a', 32));

    expect(metric('composer'))->toBe(['content_hash' => str_repeat('a', 32), 'packages' => null]);
});

it('sends the list again when the lock file changes', function () {
    ($this->writeLock)(str_repeat('a', 32));
    ComposerMetrics::markSent(str_repeat('a', 32));

    ($this->writeLock)(str_repeat('b', 32));

    expect(metric('composer.packages'))->toHaveCount(1);
});

it('sends the list again a day after the hub accepted it', function () {
    ($this->writeLock)(str_repeat('a', 32));
    ComposerMetrics::markSent(str_repeat('a', 32));

    $this->travel(25)->hours();

    expect(metric('composer.packages'))->toHaveCount(1);
});

it('reports nothing without a readable composer.lock', function () {
    expect(metric('composer'))->toBe(['content_hash' => null, 'packages' => null]);

    file_put_contents($this->lockPath, 'not json');

    expect(metric('composer'))->toBe(['content_hash' => null, 'packages' => null]);
});

it('reads the application composer.lock by default', function () {
    config(['beacon.composer_lock' => null]);

    expect(ComposerMetrics::lockPath())->toBe(base_path('composer.lock'));
});
