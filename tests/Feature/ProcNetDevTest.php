<?php

use Illuminate\Support\Facades\File;
use WatchTowerX\BeaconX\Metrics\System\ProcNetDev;

const PROC_NET_DEV = <<<'TXT'
Inter-|   Receive                                                |  Transmit
 face |bytes    packets errs drop fifo frame compressed multicast|bytes    packets errs drop fifo colls carrier compressed
    lo:  500000    4000    0    0    0     0          0         0   500000    4000    0    0    0     0       0          0
  ens3: 1200000    9000    0    0    0     0          0         0   340000    3000    0    0    0     0       0          0
  eno1:12345678901  80000    0    0    0     0          0         0  2222222   1500    0    0    0     0       0          0
docker0:   70000     600    0    0    0     0          0         0    80000     700    0    0    0     0       0          0
veth1a2b:  60000     500    0    0    0     0          0         0    50000     400    0    0    0     0       0          0
TXT;

it('reads every real interface', function () {
    expect(ProcNetDev::interfaces(PROC_NET_DEV))->toBe([
        'ens3' => ['rx' => 1200000, 'tx' => 340000],
        'eno1' => ['rx' => 12345678901, 'tx' => 2222222],
    ]);
});

it('reads counters that run into the colon', function () {
    expect(ProcNetDev::interfaces(PROC_NET_DEV)['eno1']['rx'])->toBe(12345678901);
});

it('leaves out loopback, container and tunnel interfaces', function (string $name) {
    $line = "{$name}: 100 1 0 0 0 0 0 0 200 2 0 0 0 0 0 0";

    expect(ProcNetDev::interfaces($line))->toBe([]);
})->with(['lo', 'docker0', 'veth1a2b', 'br-3f2a', 'virbr0', 'cni0', 'flannel.1', 'cali123', 'tun0', 'wg0']);

it('reads the interface of a container', function () {
    expect(ProcNetDev::interfaces("  eth0: 100 1 0 0 0 0 0 0 200 2 0 0 0 0 0 0\n"))
        ->toBe(['eth0' => ['rx' => 100, 'tx' => 200]]);
});

it('ignores lines it cannot read', function () {
    expect(ProcNetDev::interfaces(''))->toBe([])
        ->and(ProcNetDev::interfaces("eth0: 1 2 3\n"))->toBe([]);
});

it('reads the interfaces each interface sits on', function () {
    $dir = sys_get_temp_dir() . '/beaconx-net-' . uniqid();
    foreach (['eth0', 'eth1', 'bond0/lower_eth0', 'bond0/lower_eth1', 'eth0.100/lower_eth0'] as $path) {
        File::ensureDirectoryExists("{$dir}/{$path}");
    }

    try {
        expect(ProcNetDev::lowerDevices($dir))->toBe([
            'bond0' => ['eth0', 'eth1'],
            'eth0.100' => ['eth0'],
        ]);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('reads no stacked interfaces where /sys/class/net is missing', function () {
    expect(ProcNetDev::lowerDevices(sys_get_temp_dir() . '/beaconx-missing-' . uniqid()))->toBe([]);
});

it('counts stacked interfaces once, on the interfaces they sit on', function () {
    $netDev = <<<'TXT'
  eth0: 1000 1 0 0 0 0 0 0 100 1 0 0 0 0 0 0
  eth1: 2000 1 0 0 0 0 0 0 200 1 0 0 0 0 0 0
 bond0: 3000 1 0 0 0 0 0 0 300 1 0 0 0 0 0 0
bond0.100: 500 1 0 0 0 0 0 0 50 1 0 0 0 0 0 0
  eth2: 4000 1 0 0 0 0 0 0 400 1 0 0 0 0 0 0
eth2.200: 700 1 0 0 0 0 0 0 70 1 0 0 0 0 0 0
   br0: 4000 1 0 0 0 0 0 0 400 1 0 0 0 0 0 0
TXT;

    expect(ProcNetDev::interfaces($netDev, [
        'bond0' => ['eth0', 'eth1'],
        'bond0.100' => ['bond0'],
        'eth2.200' => ['eth2'],
        'br0' => ['eth2'],
    ]))->toBe([
        'eth0' => ['rx' => 1000, 'tx' => 100],
        'eth1' => ['rx' => 2000, 'tx' => 200],
        'eth2' => ['rx' => 4000, 'tx' => 400],
    ]);
});

it('keeps an interface stacked only on virtual ones', function () {
    $netDev = "lxcbr0: 900 1 0 0 0 0 0 0 90 1 0 0 0 0 0 0\nveth1a2b: 900 1 0 0 0 0 0 0 90 1 0 0 0 0 0 0\n";

    expect(ProcNetDev::interfaces($netDev, ['lxcbr0' => ['veth1a2b']]))
        ->toBe(['lxcbr0' => ['rx' => 900, 'tx' => 90]]);
});
