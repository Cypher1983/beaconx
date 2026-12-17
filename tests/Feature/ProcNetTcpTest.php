<?php

use WatchTowerX\BeaconX\Metrics\System\ProcNetTcp;

$tcp = <<<'TXT'
  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 00000000:0050 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 21345 1 0000000000000000 100 0 0 10 0
   1: 0100007F:0CEA 00000000:0000 0A 00000000:00000000 00:00000000 00000000   112        0 22011 1 0000000000000000 100 0 0 10 0
   2: 00000000:0CEA 00000000:0000 0A 00000000:00000000 00:00000000 00000000   112        0 22012 1 0000000000000000 100 0 0 10 0
   3: 0F02000A:0016 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 18003 1 0000000000000000 100 0 0 10 0
   4: 0F02000A:0016 6401A8C0:D2F4 01 00000000:00000000 02:000A7B2C 00000000     0        0 19112 4 0000000000000000 20 4 29 10 -1
   5: 0100007F:18EB 00000000:0000 0A 00000000:00000000 00:00000000 00000000   113        0 23001 1 0000000000000000 100 0 0 10 0
TXT;

$tcp6 = <<<'TXT'
  sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 00000000000000000000000000000000:01BB 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 21350 1 0000000000000000 100 0 0 10 0
   1: 00000000000000000000000001000000:0CEA 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000   112        0 22020 1 0000000000000000 100 0 0 10 0
   2: 0000000000000000FFFF00000100007F:1F90 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000    33        0 24000 1 0000000000000000 100 0 0 10 0
   3: B80D0120000000000000000001000000:0050 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 21351 1 0000000000000000 100 0 0 10 0
TXT;

it('lists the listening sockets other hosts can reach', function () use ($tcp, $tcp6) {
    expect(ProcNetTcp::listening($tcp, $tcp6))->toBe([
        ['address' => '10.0.2.15', 'port' => 22],
        ['address' => '0.0.0.0', 'port' => 80],
        ['address' => '2001:db8::1', 'port' => 80],
        ['address' => '::', 'port' => 443],
        ['address' => '0.0.0.0', 'port' => 3306],
    ]);
});

it('decodes the kernel byte order of an address', function (string $hex, ?string $address) {
    expect(ProcNetTcp::address($hex))->toBe($address);
})->with([
    'IPv4 loopback' => ['0100007F', '127.0.0.1'],
    'IPv4 private' => ['0F02000A', '10.0.2.15'],
    'IPv6 any' => [str_repeat('0', 32), '::'],
    'IPv6 loopback' => ['00000000000000000000000001000000', '::1'],
    'IPv6 mapped IPv4' => ['0000000000000000FFFF00000100007F', '::ffff:127.0.0.1'],
    'wrong length' => ['0100', null],
    'not hex' => ['ZZZZZZZZ', null],
]);

it('lists nothing from contents it cannot use', function (string $contents) {
    expect(ProcNetTcp::listening($contents))->toBe([]);
})->with([
    'empty' => '',
    'header only' => "  sl  local_address rem_address   st\n",
    'garbage' => "not a socket table\n",
]);

it('reads the socket tables under a root', function () {
    $root = sys_get_temp_dir() . '/bx-proc-' . uniqid();
    mkdir("{$root}/proc/net", 0o777, true);
    file_put_contents("{$root}/proc/net/tcp", "  sl  local_address rem_address   st\n   0: 00000000:0050 00000000:0000 0A 0\n");

    try {
        expect(ProcNetTcp::readUnder($root))->toBe([['address' => '0.0.0.0', 'port' => 80]])
            ->and(ProcNetTcp::readUnder("{$root}/missing"))->toBeNull();
    } finally {
        (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($root);
    }
});
