<?php

use WatchTowerX\BeaconX\Metrics\NpmMetrics;

beforeEach(function () {
    $this->lockPath = sys_get_temp_dir() . '/beaconx-npm-' . uniqid() . '.json';
    config(['beacon.npm_lock' => $this->lockPath, 'cache.default' => 'array']);

    $this->writeLock = fn (string $version) => file_put_contents($this->lockPath, json_encode([
        'lockfileVersion' => 3,
        'packages' => ['node_modules/axios' => ['version' => $version]],
    ]));
});

afterEach(function () {
    @unlink($this->lockPath);
});

it('sends the package list until the hub has accepted it', function () {
    ($this->writeLock)('1.7.9');
    $hash = hash_file('sha256', $this->lockPath);

    expect(metric('npm'))->toBe([
        'content_hash' => $hash,
        'packages' => [['name' => 'axios', 'version' => '1.7.9']],
    ]);

    NpmMetrics::markSent($hash);

    expect(metric('npm'))->toBe(['content_hash' => $hash, 'packages' => null]);
});

it('sends the list again when the lock file changes', function () {
    ($this->writeLock)('1.7.9');
    NpmMetrics::markSent(hash_file('sha256', $this->lockPath));

    ($this->writeLock)('1.8.0');

    expect(metric('npm.packages'))->toBe([['name' => 'axios', 'version' => '1.8.0']]);
});

it('sends the list again a day after the hub accepted it', function () {
    ($this->writeLock)('1.7.9');
    NpmMetrics::markSent(hash_file('sha256', $this->lockPath));

    $this->travel(25)->hours();

    expect(metric('npm.packages'))->toHaveCount(1);
});

it('reports nothing without a readable package-lock.json', function () {
    expect(metric('npm'))->toBe(['content_hash' => null, 'packages' => null]);

    file_put_contents($this->lockPath, 'not json');

    expect(metric('npm'))->toBe(['content_hash' => null, 'packages' => null]);
});

it('reads the application package-lock.json by default', function () {
    config(['beacon.npm_lock' => null]);

    expect(NpmMetrics::lockPath())->toBe(base_path('package-lock.json'));
});
