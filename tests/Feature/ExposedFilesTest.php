<?php

use WatchTowerX\BeaconX\Metrics\Security\ExposedFiles;

it('writes permissions as an octal mode', function (int $perms, string $mode) {
    expect(ExposedFiles::modeString($perms))->toBe($mode);
})->with([
    'regular file 0644' => [0o100644, '0644'],
    'regular file 0640' => [0o100640, '0640'],
    'setgid directory' => [0o42775, '2775'],
]);

it('tells whether every user may read a file', function (?string $mode, ?bool $readable) {
    expect(ExposedFiles::worldReadable($mode))->toBe($readable);
})->with([
    '0644' => ['0644', true],
    '0604' => ['0604', true],
    '0640' => ['0640', false],
    '0600' => ['0600', false],
    'unknown' => [null, null],
]);

it('reads no mode on Windows or for a missing file', function () {
    $file = tempnam(sys_get_temp_dir(), 'bx');

    try {
        expect(ExposedFiles::mode($file, 'Windows'))->toBeNull()
            ->and(ExposedFiles::mode($file.'.missing', 'Linux'))->toBeNull();
    } finally {
        unlink($file);
    }
});

it('reads the mode of a file on Linux', function () {
    $file = tempnam(sys_get_temp_dir(), 'bx');

    try {
        chmod($file, 0o640);
        expect(ExposedFiles::mode($file, 'Linux'))->toBe('0640');

        chmod($file, 0o644);
        expect(ExposedFiles::mode($file, 'Linux'))->toBe('0644');
    } finally {
        unlink($file);
    }
})->skip(PHP_OS_FAMILY === 'Windows', 'Windows has no Unix permissions');
