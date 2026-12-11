<?php

use WatchTowerX\BeaconX\Metrics\System\WindowsCim;

it('reads RAM, CPU and uptime from the PowerShell output', function () {
    expect(WindowsCim::parse('{"total_kb":32000000,"free_kb":8000000,"cpu":12.5,"uptime":224379}' . "\r\n"))
        ->toBe(['ram' => 75.0, 'cpu' => 12.5, 'uptime' => 224379, 'ram_total_mb' => 31250]);
});

it('reads null for a value PowerShell could not get', function () {
    expect(WindowsCim::parse('{"total_kb":32000000,"free_kb":8000000,"cpu":null,"uptime":60}'))
        ->toBe(['ram' => 75.0, 'cpu' => null, 'uptime' => 60, 'ram_total_mb' => 31250]);
});

it('reads null from output it cannot use', function (string $output) {
    expect(WindowsCim::parse($output))->toBeNull();
})->with([
    'empty' => '',
    'an error' => "Get-CimInstance : Access denied\r\n",
    'no values' => '{"total_kb":0,"free_kb":0,"cpu":null,"uptime":-1}',
]);

it('reads the values on Windows', function () {
    $values = WindowsCim::read();

    expect($values)->not->toBeNull()
        ->and($values['ram'])->toBeGreaterThan(0)->toBeLessThanOrEqual(100)
        ->and($values['uptime'])->toBeGreaterThan(0)
        ->and($values['ram_total_mb'])->toBeGreaterThan(0);
})->skip(PHP_OS_FAMILY !== 'Windows', 'Windows only');
