<?php

use WatchTowerX\BeaconX\Metrics\Composer\ComposerLock;

it('reads the content hash and production packages, sorted by name', function () {
    $lock = json_encode([
        'content-hash' => 'aa63bd1bf4e1d3fb2f3e2a4f5b6c7d8e',
        'packages' => [
            ['name' => 'nesbot/carbon', 'version' => '3.8.4'],
            ['name' => 'laravel/framework', 'version' => 'v12.75.0'],
        ],
        'packages-dev' => [
            ['name' => 'pestphp/pest', 'version' => 'v3.8.0'],
        ],
    ]);

    expect(ComposerLock::parse($lock))->toBe([
        'content_hash' => 'aa63bd1bf4e1d3fb2f3e2a4f5b6c7d8e',
        'packages' => [
            ['name' => 'laravel/framework', 'version' => 'v12.75.0'],
            ['name' => 'nesbot/carbon', 'version' => '3.8.4'],
        ],
    ]);
});

it('skips entries that are not a package with a version', function () {
    $lock = json_encode(['content-hash' => 'not-a-hash', 'packages' => [
        ['name' => 'Not A Name', 'version' => '1.0.0'],
        ['name' => 'vendor/no-version'],
        ['name' => 'vendor/blank', 'version' => ''],
        'a string',
        ['name' => 'vendor/ok', 'version' => 'dev-main'],
    ]]);

    expect(ComposerLock::parse($lock))->toBe([
        'content_hash' => null,
        'packages' => [['name' => 'vendor/ok', 'version' => 'dev-main']],
    ]);
});

it('reads nothing from contents that are not a composer.lock', function (string $contents) {
    expect(ComposerLock::parse($contents))->toBeNull();
})->with(['', '{}', '{"packages": "x"}', 'not json']);

it('reports at most the package limit', function () {
    $packages = array_map(fn (int $i) => ['name' => sprintf('vendor/package-%04d', $i), 'version' => '1.0.0'], range(1, ComposerLock::MAX_PACKAGES + 5));

    expect(ComposerLock::parse(json_encode(['packages' => $packages]))['packages'])->toHaveCount(ComposerLock::MAX_PACKAGES);
});
