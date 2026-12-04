<?php

use WatchTowerX\BeaconX\Metrics\System\ProcUptime;

it('reads the whole seconds since boot', function () {
    expect(ProcUptime::seconds("350735.47 1398765.12\n"))->toBe(350735);
});

it('reads an uptime without a fraction', function () {
    expect(ProcUptime::seconds('42 160'))->toBe(42);
});

it('reads null from contents it cannot use', function (string $contents) {
    expect(ProcUptime::seconds($contents))->toBeNull();
})->with([
    'empty' => '',
    'not a number' => "up 3 days\n",
    'negative' => "-5.00 10.00\n",
]);
