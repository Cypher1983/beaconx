<?php

use WatchTowerX\BeaconX\Cron\CronWrapper;
use WatchTowerX\BeaconX\Cron\RunLog;
use WatchTowerX\BeaconX\Cron\StatusFile;
use WatchTowerX\BeaconX\Metrics\CronMetrics;

beforeEach(function () {
    $this->directory = sys_get_temp_dir() . '/beaconx-runs-' . bin2hex(random_bytes(4));
    config(['beacon.cron_dir' => $this->directory, 'cache.default' => 'array']);
    $this->log = new RunLog($this->directory);
    $this->run = fn (string $finishedAt, array $overrides = []) => array_merge([
        'name' => 'backup',
        'status' => 'success',
        'started_at' => '2026-12-09T02:00:00Z',
        'finished_at' => $finishedAt,
        'duration_ms' => 1000,
        'exit_code' => 0,
        'pid' => 4242,
    ], $overrides);
});

afterEach(function () {
    if (is_dir($this->directory)) {
        foreach (array_diff(scandir($this->directory), ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }

        rmdir($this->directory);
    }
});

it('keeps each finished run without its process details', function () {
    $this->log->append('backup', ($this->run)('2026-12-09T02:01:00Z'));
    $this->log->append('backup', ($this->run)('2026-12-09T03:01:00Z', ['status' => 'failed', 'exit_code' => 2]));

    $runs = $this->log->since('backup', null);

    expect($runs)->toHaveCount(2)
        ->and($runs[1])->toBe([
            'name' => 'backup', 'status' => 'failed', 'started_at' => '2026-12-09T02:00:00Z',
            'finished_at' => '2026-12-09T03:01:00Z', 'duration_ms' => 1000, 'exit_code' => 2,
        ]);
});

it('keeps only the newest runs', function () {
    for ($i = 0; $i < RunLog::MAX_RUNS + 5; $i++) {
        $this->log->append('backup', ($this->run)(sprintf('2026-12-09T%02d:%02d:00Z', intdiv($i, 60), $i % 60)));
    }

    $runs = $this->log->since('backup', null);

    expect($runs)->toHaveCount(RunLog::MAX_RUNS)
        ->and($runs[0]['finished_at'])->toBe('2026-12-09T00:05:00Z');
});

it('gives the runs that finished after a time, skipping lines it cannot read', function () {
    $this->log->append('backup', ($this->run)('2026-12-09T02:01:00Z'));
    file_put_contents($this->log->path('backup'), "not json\n", FILE_APPEND);
    $this->log->append('backup', ($this->run)('2026-12-09T03:01:00Z'));

    expect(array_column($this->log->since('backup', '2026-12-09T02:01:00Z'), 'finished_at'))->toBe(['2026-12-09T03:01:00Z']);
});

it('refuses a job name that is not a file name', function () {
    $this->log->append('../etc', ($this->run)('2026-12-09T02:01:00Z'));
})->throws(RuntimeException::class);

it('is written by the wrapper when a job finishes', function () {
    $stdio = [tmpfile(), tmpfile(), tmpfile()];
    $wrapper = new CronWrapper(new StatusFile($this->directory), $stdio);

    $wrapper->run('backup', [PHP_BINARY, '-r', 'exit(3);']);

    expect($this->log->since('backup', null))->toHaveCount(1)
        ->and($this->log->since('backup', null)[0])->toMatchArray(['name' => 'backup', 'status' => 'failed', 'exit_code' => 3]);
});

it('reports every run since the last one the hub accepted, oldest first', function () {
    $this->log->append('sync', ($this->run)('2026-12-09T02:05:00Z', ['name' => 'sync']));
    $this->log->append('backup', ($this->run)('2026-12-09T02:01:00Z'));
    $this->log->append('backup', ($this->run)('2026-12-09T02:10:00Z', ['status' => 'weird']));

    expect(metric('cron.runs'))->toBe([
        ['name' => 'backup', 'status' => 'success', 'started_at' => '2026-12-09T02:00:00Z', 'finished_at' => '2026-12-09T02:01:00Z', 'duration_ms' => 1000, 'exit_code' => 0],
        ['name' => 'sync', 'status' => 'success', 'started_at' => '2026-12-09T02:00:00Z', 'finished_at' => '2026-12-09T02:05:00Z', 'duration_ms' => 1000, 'exit_code' => 0],
        ['name' => 'backup', 'status' => null, 'started_at' => '2026-12-09T02:00:00Z', 'finished_at' => '2026-12-09T02:10:00Z', 'duration_ms' => 1000, 'exit_code' => 0],
    ]);

    CronMetrics::markSent('2026-12-09T02:05:00Z');

    expect(array_column(metric('cron.runs'), 'finished_at'))->toBe(['2026-12-09T02:10:00Z']);
});

it('names the newest run of a report', function () {
    expect(CronMetrics::newestFinishedAt([['finished_at' => '2026-12-09T02:01:00Z'], ['finished_at' => '2026-12-09T03:00:00Z'], 'junk']))
        ->toBe('2026-12-09T03:00:00Z')
        ->and(CronMetrics::newestFinishedAt([]))->toBeNull();
});
