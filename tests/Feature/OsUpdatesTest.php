<?php

use WatchTowerX\BeaconX\Metrics\System\OsUpdates;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/beaconx-os-updates-' . uniqid();
    mkdir($this->root . '/var/run', 0777, true);
});

afterEach(function () {
    @unlink($this->root . '/var/run/reboot-required');
    @unlink($this->root . '/var/lib/update-notifier/updates-available');
    @rmdir($this->root . '/var/lib/update-notifier');
    @rmdir($this->root . '/var/run');
    @rmdir($this->root . '/var/lib/dpkg');
    @rmdir($this->root . '/var/lib');
    @rmdir($this->root . '/var');
    @rmdir($this->root);
});

it('reports a pending reboot on Debian and Ubuntu', function () {
    mkdir($this->root . '/var/lib/dpkg', 0777, true);
    touch($this->root . '/var/run/reboot-required');

    expect(OsUpdates::readUnder($this->root))->toMatchArray(['reboot_required' => true]);
});

it('reports no pending reboot when Debian has not flagged one', function () {
    mkdir($this->root . '/var/lib/dpkg', 0777, true);

    expect(OsUpdates::readUnder($this->root))->toMatchArray(['reboot_required' => false]);
});

it('reports nothing where the system keeps neither file', function () {
    expect(OsUpdates::readUnder($this->root))->toBe(['reboot_required' => null, 'pending' => null, 'security' => null, 'checked_at' => null]);
});

it('reads this machine without failing', function () {
    expect(array_keys(OsUpdates::read()))->toBe(['reboot_required', 'pending', 'security', 'checked_at']);
});

it("reads the pending updates Ubuntu's update-notifier counted, and when", function () {
    mkdir($this->root . '/var/lib/update-notifier', 0777, true);
    $file = $this->root . '/var/lib/update-notifier/updates-available';
    file_put_contents($file, "\n12 updates can be applied immediately.\n5 of these updates are standard security updates.\n");
    touch($file, 1765432100);

    expect(OsUpdates::readUnder($this->root))->toMatchArray([
        'pending' => 12,
        'security' => 5,
        'checked_at' => gmdate('Y-m-d\TH:i:s\Z', 1765432100),
    ]);
});

it('parses the wordings of each Ubuntu release', function (string $contents, array $expected) {
    expect(OsUpdates::parseUpdatesAvailable($contents))->toBe($expected);
})->with([
    '22.04+' => [
        "\n12 updates can be applied immediately.\n5 of these updates are standard security updates.\nTo see these additional updates run: apt list --upgradable\n",
        ['pending' => 12, 'security' => 5],
    ],
    '22.04+, one each' => [
        "1 update can be applied immediately.\n1 of these updates is a standard security update.\n",
        ['pending' => 1, 'security' => 1],
    ],
    '22.04+, none, no security line' => ["\n0 updates can be applied immediately.\n\n", ['pending' => 0, 'security' => 0]],
    '22.04+, with ESM offers left out' => [
        "Expanded Security Maintenance for Applications is not enabled.\n\n3 updates can be applied immediately.\nTo see these additional updates run: apt list --upgradable\n\n7 additional security updates can be applied with ESM Apps.\nLearn more about enabling ESM Apps service at https://ubuntu.com/esm\n",
        ['pending' => 3, 'security' => 0],
    ],
    '20.04' => ["8 updates can be installed immediately.\n2 of these updates are security updates.\n", ['pending' => 8, 'security' => 2]],
    '18.04' => ["14 packages can be updated.\n6 updates are security updates.\n", ['pending' => 14, 'security' => 6]],
    'another locale' => ["12 Aktualisierungen können sofort angewendet werden.\n", ['pending' => null, 'security' => null]],
    'empty' => ['', ['pending' => null, 'security' => null]],
]);
