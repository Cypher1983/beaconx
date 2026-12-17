<?php

use WatchTowerX\BeaconX\Metrics\Npm\NpmLock;

it('reads the production packages of a lockfile v3', function () {
    $json = json_encode([
        'name' => 'app',
        'lockfileVersion' => 3,
        'packages' => [
            '' => ['name' => 'app', 'devDependencies' => ['vite' => '^6.0.0']],
            'node_modules/axios' => ['version' => '1.7.9'],
            'node_modules/@vue/shared' => ['version' => '3.5.13'],
            'node_modules/vite' => ['version' => '6.0.7', 'dev' => true],
            'node_modules/fsevents' => ['version' => '2.3.3', 'devOptional' => true, 'optional' => true],
            'node_modules/axios/node_modules/form-data' => ['version' => '4.0.1'],
            'node_modules/form-data' => ['version' => '4.0.1'],
            'node_modules/my-lodash' => ['name' => 'lodash', 'version' => '4.17.21'],
            'node_modules/local-pkg' => ['resolved' => 'packages/local-pkg', 'link' => true],
            'node_modules/from-git' => ['version' => 'git+ssh://git@github.com/acme/from-git.git#abc123'],
        ],
    ]);

    expect(NpmLock::parse($json))->toBe([
        'content_hash' => hash('sha256', $json),
        'packages' => [
            ['name' => '@vue/shared', 'version' => '3.5.13'],
            ['name' => 'axios', 'version' => '1.7.9'],
            ['name' => 'form-data', 'version' => '4.0.1'],
            ['name' => 'lodash', 'version' => '4.17.21'],
        ],
    ]);
});

it('keeps each installed version of a package once', function () {
    $json = json_encode(['lockfileVersion' => 2, 'packages' => [
        'node_modules/semver' => ['version' => '7.6.3'],
        'node_modules/a/node_modules/semver' => ['version' => '6.3.1'],
        'node_modules/b/node_modules/semver' => ['version' => '6.3.1'],
    ]]);

    expect(NpmLock::parse($json)['packages'])->toBe([
        ['name' => 'semver', 'version' => '6.3.1'],
        ['name' => 'semver', 'version' => '7.6.3'],
    ]);
});

it('reads the nested dependencies of a lockfile v1', function () {
    $json = json_encode(['lockfileVersion' => 1, 'dependencies' => [
        'axios' => ['version' => '0.21.1', 'dependencies' => [
            'follow-redirects' => ['version' => '1.14.0'],
        ]],
        'webpack' => ['version' => '5.0.0', 'dev' => true, 'dependencies' => [
            'acorn' => ['version' => '8.0.0', 'dev' => true],
        ]],
    ]]);

    expect(NpmLock::parse($json)['packages'])->toBe([
        ['name' => 'axios', 'version' => '0.21.1'],
        ['name' => 'follow-redirects', 'version' => '1.14.0'],
    ]);
});

it('skips names and versions npm would not install', function () {
    $json = json_encode(['lockfileVersion' => 3, 'packages' => [
        'node_modules/../../etc' => ['version' => '1.0.0'],
        'node_modules/ok' => ['version' => str_repeat('1', 101)],
        'node_modules/no-version' => [],
        'node_modules/bad name' => ['version' => '1.0.0'],
    ]]);

    expect(NpmLock::parse($json)['packages'])->toBe([]);
});

it('reads nothing that is not a package-lock.json', function (string $contents) {
    expect(NpmLock::parse($contents))->toBeNull();
})->with([
    'not json' => ['not json'],
    'a package.json' => [json_encode(['name' => 'app', 'dependencies' => ['axios' => '^1.0']])],
    'no packages' => [json_encode(['lockfileVersion' => 3])],
]);
