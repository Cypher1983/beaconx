<?php

namespace WatchTowerX\BeaconX\Cron;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Whether a cron job has missed a run: its schedule was due, more than the
 * grace period ago, and the job has not started since.
 */
class Overdue
{
    /**
     * @param string $schedule Cron expression, e.g. "0 2 * * *"
     * @param ?string $startedAt When the job last started (ISO 8601), null if never
     * @param int $graceMinutes How late a run may start before it is overdue
     * @param string $timezone Timezone the schedule is written in, as cron runs it
     *
     * @throws InvalidArgumentException for an invalid expression or timezone
     */
    public static function check(
        string $schedule,
        ?string $startedAt,
        DateTimeInterface $now,
        int $graceMinutes = 5,
        string $timezone = 'UTC',
    ): bool {
        if (!CronExpression::isValidExpression($schedule)) {
            throw new InvalidArgumentException("Invalid cron expression: {$schedule}");
        }

        try {
            $zone = new DateTimeZone($timezone);
        } catch (\Exception $e) {
            throw new InvalidArgumentException("Invalid timezone: {$timezone}");
        }

        // The latest run that should have started by now, grace included
        $latest = DateTimeImmutable::createFromInterface($now)
            ->modify('-' . max(0, $graceMinutes) . ' minutes')
            ->setTimezone($zone);

        $due = (new CronExpression($schedule))->getPreviousRunDate($latest, 0, true, $timezone);

        if ($startedAt === null) {
            return true;
        }

        try {
            $started = new DateTimeImmutable($startedAt);
        } catch (\Exception $e) {
            return true;
        }

        return $started < $due;
    }
}
