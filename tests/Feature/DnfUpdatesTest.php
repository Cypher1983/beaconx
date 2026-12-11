<?php

use WatchTowerX\BeaconX\Metrics\System\DnfUpdates;

it('counts the packages dnf check-update lists', function (string $output, ?int $exitCode, ?int $expected) {
    expect(DnfUpdates::parseCheckUpdate($output, $exitCode))->toBe($expected);
})->with([
    'updates' => [
        "\nkernel.x86_64                4.18.0-553.30.1.el8_10      baseos\nopenssl-libs.x86_64          1:1.1.1k-14.el8_10          baseos\n",
        100,
        2,
    ],
    'a long name wrapped onto two lines' => [
        "\nkernel.x86_64                4.18.0-553.30.1.el8_10      baseos\npython3-some-very-long-package-name.noarch\n                             1.2-3.el8_10                appstream\n",
        100,
        2,
    ],
    'obsoleted packages are not counted again' => [
        "\nkernel.x86_64    4.18.0-553.30.1.el8_10    baseos\nObsoleting Packages\ngrub2-tools.x86_64    1:2.02-158.el8    baseos\n    grub2-tools.x86_64    1:2.02-156.el8    @baseos\n",
        100,
        1,
    ],
    'none pending' => ['', 0, 0],
    'dnf failed' => ['Error: Cache-only enabled but no cache for \'baseos\'', 1, null],
    'timed out' => ['', 124, null],
    'could not run' => ['', null, null],
]);

it('gives no counts where dnf is not installed', function () {
    if (is_executable('/usr/bin/dnf')) {
        $this->markTestSkipped('dnf is installed here');
    }

    expect(DnfUpdates::read())->toBe(['pending' => null, 'security' => null, 'checked_at' => null]);
});
