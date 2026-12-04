<?php

use WatchTowerX\BeaconX\Metrics\System\Iostat;

it('reads every whole disk', function () {
    $output = <<<'TXT'
Linux 5.15.0-91-generic (web01) 	12/04/2026 	_x86_64_	(4 CPU)

Device            r/s     rkB/s   rrqm/s  %rrqm r_await rareq-sz     w/s     wkB/s   wrqm/s  %wrqm w_await wareq-sz     d/s     dkB/s   drqm/s  %drqm d_await dareq-sz     f/s f_await  aqu-sz  %util
loop0            0.01      0.05     0.00   0.00    0.21     5.43    0.00      0.00     0.00   0.00    0.00     0.00    0.00      0.00     0.00   0.00    0.00     0.00    0.00    0.00    0.00   0.00
sda              1.50     40.00     0.10   6.25    0.80    26.67    3.25     80.00     1.00  23.53    1.20    24.62    0.00      0.00     0.00   0.00    0.00     0.00    0.50    0.40    0.01   0.30
nvme0n1         12.75    500.00     0.00   0.00    0.10    39.22    8.40    300.00     0.00   0.00    0.30    35.71    0.00      0.00     0.00   0.00    0.00     0.00    0.00    0.00    0.01   1.10
dm-0             1.50     40.00     0.00   0.00    0.90    26.67    4.25     80.00     0.00   0.00    1.50    18.82    0.00      0.00     0.00   0.00    0.00     0.00    0.00    0.00    0.01   0.30
TXT;

    expect(Iostat::devices($output))->toBe([
        'sda' => ['reads' => 1.5, 'writes' => 3.25],
        'nvme0n1' => ['reads' => 12.75, 'writes' => 8.4],
    ]);
});

it('finds the columns in the layout of older sysstat versions', function () {
    $output = <<<'TXT'
Linux 3.10.0-1160.el7.x86_64 (db01) 	12/04/2026 	_x86_64_	(2 CPU)

Device:         rrqm/s   wrqm/s     r/s     w/s    rkB/s    wkB/s avgrq-sz avgqu-sz   await r_await w_await  svctm  %util
vda               0.01     0.52    0.60    2.10    20.00    40.00    44.44     0.00    1.00    0.50    1.10   0.20   0.05
TXT;

    expect(Iostat::devices($output))->toBe(['vda' => ['reads' => 0.6, 'writes' => 2.1]]);
});

it('reads whole disks of every kind', function (string $name) {
    expect(Iostat::devices("Device r/s w/s\n{$name} 1.00 2.00\n"))->toHaveKey($name);
})->with(['sda', 'sdab', 'vdb', 'xvdc', 'nvme0n1', 'nvme1n2', 'mmcblk0']);

it('leaves out partitions, RAID, LVM and loop devices', function (string $name) {
    expect(Iostat::devices("Device r/s w/s\n{$name} 1.00 2.00\n"))->toBe([]);
})->with(['sda1', 'nvme0n1p1', 'mmcblk0p1', 'md0', 'dm-0', 'loop0', 'sr0']);

it('ignores output it cannot read', function () {
    expect(Iostat::devices(''))->toBe([])
        ->and(Iostat::devices("sda 1.00 2.00\n"))->toBe([])
        ->and(Iostat::devices("Device rkB/s wkB/s\nsda 1.00 2.00\n"))->toBe([])
        ->and(Iostat::devices("Device r/s w/s\nsda 1.00\n"))->toBe([]);
});
