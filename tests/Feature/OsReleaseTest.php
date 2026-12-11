<?php

use WatchTowerX\BeaconX\Metrics\System\OsRelease;

it('reads the name and version without the codename', function (string $contents, array $expected) {
    expect(OsRelease::parse($contents))->toBe($expected);
})->with([
    'Ubuntu' => [
        "PRETTY_NAME=\"Ubuntu 24.04.1 LTS\"\nNAME=\"Ubuntu\"\nVERSION_ID=\"24.04\"\nVERSION=\"24.04.1 LTS (Noble Numbat)\"\nID=ubuntu\n",
        ['name' => 'Ubuntu', 'version' => '24.04.1 LTS'],
    ],
    'Debian' => [
        "NAME=\"Debian GNU/Linux\"\nVERSION_ID=\"12\"\nVERSION=\"12 (bookworm)\"\n",
        ['name' => 'Debian GNU/Linux', 'version' => '12'],
    ],
    'AlmaLinux (cPanel)' => [
        "NAME=\"AlmaLinux\"\r\nVERSION=\"8.10 (Cerulean Leopard)\"\r\nVERSION_ID=\"8.10\"\r\n",
        ['name' => 'AlmaLinux', 'version' => '8.10'],
    ],
    'Alpine, VERSION_ID only, unquoted' => [
        "NAME=\"Alpine Linux\"\nID=alpine\nVERSION_ID=3.20.3\n",
        ['name' => 'Alpine Linux', 'version' => '3.20.3'],
    ],
    'Arch, rolling, no version' => [
        "NAME=\"Arch Linux\"\nID=arch\nBUILD_ID=rolling\n",
        ['name' => 'Arch Linux', 'version' => null],
    ],
    'empty' => ['', ['name' => null, 'version' => null]],
]);

it('reads the kernel and an OS name on this machine', function () {
    $os = OsRelease::read();

    expect(array_keys($os))->toBe(['os_name', 'os_version', 'kernel'])
        ->and($os['kernel'])->toBe(php_uname('r'))
        ->and($os['os_name'])->toBeString();
});
