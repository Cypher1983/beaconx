<?php

use WatchTowerX\BeaconX\Metrics\System\OsUpdates;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/beaconx-os-updates-' . uniqid();
    mkdir($this->root . '/var/run', 0777, true);
});

afterEach(function () {
    @unlink($this->root . '/var/run/reboot-required');
    @rmdir($this->root . '/var/run');
    @rmdir($this->root . '/var/lib/dpkg');
    @rmdir($this->root . '/var/lib');
    @rmdir($this->root . '/var');
    @rmdir($this->root);
});

it('reports a pending reboot on Debian and Ubuntu', function () {
    mkdir($this->root . '/var/lib/dpkg', 0777, true);
    touch($this->root . '/var/run/reboot-required');

    expect(OsUpdates::readUnder($this->root))->toBe(['reboot_required' => true]);
});

it('reports no pending reboot when Debian has not flagged one', function () {
    mkdir($this->root . '/var/lib/dpkg', 0777, true);

    expect(OsUpdates::readUnder($this->root))->toBe(['reboot_required' => false]);
});

it('cannot tell on systems that do not flag reboots', function () {
    expect(OsUpdates::readUnder($this->root))->toBe(['reboot_required' => null]);
});

it('reads this machine without failing', function () {
    expect(OsUpdates::read()['reboot_required'])->toBeIn([true, false, null]);
});
