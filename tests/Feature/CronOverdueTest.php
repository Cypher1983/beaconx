<?php

use WatchTowerX\BeaconX\Cron\Overdue;

$at = fn (string $time) => new DateTimeImmutable($time);

it('is not overdue when the job started at its last due time', function () use ($at) {
    expect(Overdue::check('0 2 * * *', '2026-12-09T02:00:00Z', $at('2026-12-09T10:00:00Z')))->toBeFalse();
});

it('is overdue when the job has not started since it was due', function () use ($at) {
    expect(Overdue::check('0 2 * * *', '2026-12-08T02:00:01Z', $at('2026-12-09T10:00:00Z')))->toBeTrue();
});

it('allows a run to start late within the grace period', function () use ($at) {
    $started = '2026-12-08T02:00:00Z';

    expect(Overdue::check('0 2 * * *', $started, $at('2026-12-09T02:04:59Z')))->toBeFalse()
        ->and(Overdue::check('0 2 * * *', $started, $at('2026-12-09T02:05:00Z')))->toBeTrue()
        ->and(Overdue::check('0 2 * * *', $started, $at('2026-12-09T02:14:59Z'), 15))->toBeFalse();
});

it('is overdue when the job has never run', function () use ($at) {
    expect(Overdue::check('*/15 * * * *', null, $at('2026-12-09T10:00:00Z')))->toBeTrue();
});

it('is overdue when the start time cannot be read', function () use ($at) {
    expect(Overdue::check('0 2 * * *', 'yesterday-ish', $at('2026-12-09T10:00:00Z')))->toBeTrue();
});

it('reads the schedule in the given timezone', function () use ($at) {
    // 02:00 in Johannesburg (UTC+2) is 00:00 UTC
    $now = $at('2026-12-09T00:30:00Z');

    expect(Overdue::check('0 2 * * *', '2026-12-08T00:00:00Z', $now, 5, 'Africa/Johannesburg'))->toBeTrue()
        ->and(Overdue::check('0 2 * * *', '2026-12-09T00:00:00Z', $now, 5, 'Africa/Johannesburg'))->toBeFalse()
        ->and(Overdue::check('0 2 * * *', '2026-12-08T02:00:00Z', $now, 5, 'UTC'))->toBeFalse();
});

it('accepts cron aliases', function () use ($at) {
    expect(Overdue::check('@hourly', '2026-12-09T09:00:00Z', $at('2026-12-09T09:30:00Z')))->toBeFalse()
        ->and(Overdue::check('@hourly', '2026-12-09T08:00:00Z', $at('2026-12-09T09:30:00Z')))->toBeTrue();
});

it('rejects an invalid schedule or timezone', function (string $schedule, string $timezone) use ($at) {
    Overdue::check($schedule, null, $at('2026-12-09T10:00:00Z'), 5, $timezone);
})->throws(InvalidArgumentException::class)->with([
    'schedule' => ['every night', 'UTC'],
    'timezone' => ['0 2 * * *', 'Mars/Olympus'],
]);
