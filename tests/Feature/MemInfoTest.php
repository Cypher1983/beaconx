<?php

use WatchTowerX\BeaconX\Metrics\System\MemInfo;

it('counts memory that is not available as in use', function () {
    $meminfo = <<<'TXT'
MemTotal:       16000000 kB
MemFree:         1000000 kB
MemAvailable:   12000000 kB
Buffers:          500000 kB
Cached:          9000000 kB
Active(anon):    2000000 kB
TXT;

    expect(MemInfo::usedPercent($meminfo))->toBe(25.0);
});

it('counts buffers and page cache as available on kernels without MemAvailable', function () {
    $meminfo = "MemTotal:  8000000 kB\nMemFree:   1000000 kB\nBuffers:    500000 kB\nCached:    2500000 kB\n";

    expect(MemInfo::usedPercent($meminfo))->toBe(50.0);
});

it('rounds to two decimals', function () {
    expect(MemInfo::usedPercent("MemTotal: 3 kB\nMemAvailable: 2 kB\n"))->toBe(33.33);
});

it('reads null from contents it cannot use', function (string $meminfo) {
    expect(MemInfo::usedPercent($meminfo))->toBeNull();
})->with([
    'empty' => '',
    'no total' => "MemFree: 1000 kB\nMemAvailable: 2000 kB\n",
    'zero total' => "MemTotal: 0 kB\nMemAvailable: 0 kB\n",
    'nothing available to read' => "MemTotal: 8000000 kB\nMemFree: 1000000 kB\n",
]);

it('reads the total memory in MB', function () {
    expect(MemInfo::totalMb("MemTotal:       16318412 kB\nMemFree:         1234567 kB\n"))->toBe(15936);
});

it('reads no total from contents without MemTotal', function () {
    expect(MemInfo::totalMb("MemFree:         1234567 kB\n"))->toBeNull();
});
