<?php

use WatchTowerX\BeaconX\Metrics\System\DiskUsage;

it('measures the disk holding the application by default', function () {
    config(['beacon.disk_path' => null]);

    expect(DiskUsage::path())->toBe(base_path());
});

it('measures the configured disk path', function () {
    config(['beacon.disk_path' => sys_get_temp_dir()]);

    expect(DiskUsage::path())->toBe(sys_get_temp_dir());
});

it('reports the percentage of the disk in use', function () {
    expect(DiskUsage::percent(sys_get_temp_dir()))->toBeFloat()->toBeGreaterThan(0)->toBeLessThanOrEqual(100);
});

it('reports null for a path that does not exist', function () {
    expect(DiskUsage::percent(sys_get_temp_dir() . '/beaconx-missing-' . uniqid()))->toBeNull();
});

it('reports the size of the disk in GiB', function () {
    expect(DiskUsage::totalGb(sys_get_temp_dir()))->toBeFloat()->toBeGreaterThan(0);
});

it('reports no size for a path that does not exist', function () {
    expect(DiskUsage::totalGb(sys_get_temp_dir() . '/beaconx-missing-' . uniqid()))->toBeNull();
});
