<?php

namespace WatchTowerX\BeaconX\Database;

use Illuminate\Support\Facades\Cache;

/**
 * Turns server counters that only ever grow (deadlocks since start-up, SQL
 * Server's "per second" counters) into values for the interval since the
 * previous report. The previous reading is kept in the cache, keyed by the
 * monitoring connection and the app database like the heavy metric cache, so
 * tenants never share a baseline.
 *
 * The first reading has no baseline and reports null, as does any reading
 * while the cache is unavailable.
 */
class CounterSamples
{
    /** Hours a reading is kept as the baseline for the next one */
    private const BASELINE_HOURS = 24;

    public function __construct(private MonitorConnections $connections)
    {
    }

    /**
     * How much the counter grew since the previous reading. A counter lower
     * than before means the server restarted, so its whole value is new.
     */
    public function sinceLast(string $metric, ?int $value): ?int
    {
        $previous = $this->swap($metric, $value);
        if ($value === null || $previous === null) {
            return null;
        }

        return $value >= $previous['value'] ? $value - $previous['value'] : $value;
    }

    /**
     * The counter's average growth per second since the previous reading,
     * rounded to a whole number. null after a server restart, when the time
     * the new count covers is unknown.
     */
    public function perSecond(string $metric, ?int $value): ?int
    {
        $previous = $this->swap($metric, $value);
        if ($value === null || $previous === null || $value < $previous['value']) {
            return null;
        }

        $elapsed = $this->now() - $previous['at'];

        return $elapsed > 0 ? (int) round(($value - $previous['value']) / $elapsed) : null;
    }

    /**
     * Store this reading as the new baseline and return the previous one.
     *
     * @return array{value: int, at: float}|null
     */
    private function swap(string $metric, ?int $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $key = 'beaconx:counter:' . $metric . ':' . md5($this->connections->monitorConnectionName() . '|' . $this->connections->appDatabaseName());

        try {
            $previous = Cache::get($key);
            Cache::put($key, ['value' => $value, 'at' => $this->now()], now()->addHours(self::BASELINE_HOURS));
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($previous) && isset($previous['value'], $previous['at']) ? $previous : null;
    }

    private function now(): float
    {
        return now()->getTimestampMs() / 1000;
    }
}
