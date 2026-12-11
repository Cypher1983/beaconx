<?php

use WatchTowerX\BeaconX\Metrics\System\CpuInfo;

it('counts the logical CPUs', function () {
    $cpuinfo = "processor\t: 0\nvendor_id\t: GenuineIntel\n\nprocessor\t: 1\nvendor_id\t: GenuineIntel\n\n"
        . "processor\t: 2\nvendor_id\t: GenuineIntel\n\nprocessor\t: 3\nvendor_id\t: GenuineIntel\n";

    expect(CpuInfo::cores($cpuinfo))->toBe(4);
});

it('counts ARM CPUs, whose blocks also start with processor', function () {
    expect(CpuInfo::cores("processor\t: 0\nBogoMIPS\t: 50.00\n\nprocessor\t: 1\nBogoMIPS\t: 50.00\n"))->toBe(2);
});

it('reads no count from contents that list no CPU', function () {
    expect(CpuInfo::cores("model name\t: Some CPU\n"))->toBeNull()
        ->and(CpuInfo::cores(''))->toBeNull();
});

it('reads the CPUs on Linux', function () {
    expect(CpuInfo::cores((string) file_get_contents('/proc/cpuinfo')))->toBeGreaterThan(0);
})->skip(!is_readable('/proc/cpuinfo'), 'Linux only');
