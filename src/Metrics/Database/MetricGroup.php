<?php

namespace WatchTowerX\BeaconX\Metrics\Database;

use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;
use WatchTowerX\BeaconX\Database\CounterSamples;
use WatchTowerX\BeaconX\Database\MonitorConnections;

/**
 * A group of related database metrics. Every group queries the same shared
 * MonitorConnections, so a connection is opened (or found broken) once per run.
 */
abstract class MetricGroup
{
    use LogsThrottledWarnings;

    protected CounterSamples $counters;

    public function __construct(protected MonitorConnections $connections)
    {
        // For counters that only grow, reported per interval between reports
        $this->counters = new CounterSamples($connections);
    }
}
