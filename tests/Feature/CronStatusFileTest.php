<?php

use WatchTowerX\BeaconX\Cron\StatusFile;

beforeEach(function () {
    $this->directory = sys_get_temp_dir() . '/beaconx-cron-' . bin2hex(random_bytes(4));
    $this->status = new StatusFile($this->directory);
});

afterEach(function () {
    foreach (glob($this->directory . '/*') ?: [] as $file) {
        unlink($file);
    }

    if (is_dir($this->directory)) {
        rmdir($this->directory);
    }
});

it('accepts job names that are safe file names', function (string $name) {
    expect(StatusFile::isValidName($name))->toBeTrue();
})->with(['backup', 'nightly-report', 'db_vacuum', 'v2.sync', '0']);

it('rejects job names that are not safe file names', function (string $name) {
    expect(StatusFile::isValidName($name))->toBeFalse();
})->with([
    'empty' => '',
    'parent directory' => '../backup',
    'path' => 'jobs/backup',
    'windows path' => 'jobs\\backup',
    'hidden' => '.backup',
    'space' => 'night backup',
    'too long' => str_repeat('a', 101),
]);

it('refuses a path for an invalid name', function () {
    $this->status->path('../etc/passwd');
})->throws(RuntimeException::class);

it('creates the directory and writes the record as JSON', function () {
    $this->status->write('backup', ['name' => 'backup', 'exit_code' => 0]);

    expect(json_decode(file_get_contents($this->directory . '/backup.json'), true))
        ->toBe(['name' => 'backup', 'exit_code' => 0]);
});

it('reads back what it wrote', function () {
    $this->status->write('backup', ['status' => 'running']);
    $this->status->write('backup', ['status' => 'success']);

    expect($this->status->read('backup'))->toBe(['status' => 'success']);
});

it('leaves no temporary files behind', function () {
    $this->status->write('backup', ['status' => 'success']);

    expect(array_map('basename', glob($this->directory . '/*')))->toBe(['backup.json']);
});

it('reads null for a job without a record', function () {
    expect($this->status->read('backup'))->toBeNull();
});

it('reads null for a record that is not JSON', function () {
    mkdir($this->directory);
    file_put_contents($this->directory . '/backup.json', 'not json');

    expect($this->status->read('backup'))->toBeNull();
});

it('throws when the directory cannot be created', function () {
    // A file where the directory should be: mkdir fails on every platform
    file_put_contents($this->directory, '');

    try {
        (new StatusFile($this->directory))->write('backup', []);
    } finally {
        unlink($this->directory);
    }
})->throws(RuntimeException::class);
