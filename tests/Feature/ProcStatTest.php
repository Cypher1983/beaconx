<?php

use WatchTowerX\BeaconX\Metrics\System\ProcStat;

// cpu  user nice system idle iowait irq softirq steal guest guest_nice
const PROC_STAT_BEFORE = "cpu  100 0 50 800 50 0 0 0 0 0\ncpu0 50 0 25 400 25 0 0 0 0 0\nintr 12345\nctxt 999\n";
const PROC_STAT_AFTER = "cpu  160 0 70 900 70 0 0 0 0 0\ncpu0 80 0 35 450 35 0 0 0 0 0\nintr 12400\nctxt 1050\n";

it('measures the busy share of the time between two snapshots', function () {
    // 200 ticks passed, 120 of them idle or waiting for I/O
    expect(ProcStat::busyPercent(PROC_STAT_BEFORE, PROC_STAT_AFTER))->toBe(40.0);
});

it('leaves out guest time, which is already counted as user time', function () {
    $after = str_replace('cpu  160 0 70 900 70 0 0 0 0 0', 'cpu  160 0 70 900 70 0 0 0 55 5', PROC_STAT_AFTER);

    expect(ProcStat::busyPercent(PROC_STAT_BEFORE, $after))->toBe(40.0);
});

it('reads kernels that report only the first four columns', function () {
    expect(ProcStat::busyPercent("cpu 100 0 50 800\n", "cpu 130 0 70 850\n"))->toBe(50.0);
});

it('reports null when no time passed', function () {
    expect(ProcStat::busyPercent(PROC_STAT_BEFORE, PROC_STAT_BEFORE))->toBeNull();
});

it('reports null when a snapshot has no cpu line', function () {
    expect(ProcStat::busyPercent('', PROC_STAT_AFTER))->toBeNull()
        ->and(ProcStat::busyPercent(PROC_STAT_BEFORE, "intr 1\n"))->toBeNull();
});
