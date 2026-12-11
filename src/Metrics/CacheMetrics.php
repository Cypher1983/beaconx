<?php

namespace WatchTowerX\BeaconX\Metrics;

use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;

/**
 * Cache driver and, for Redis, size, hit/miss counters and server version.
 */
class CacheMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        try {
            $cache = app('cache');
            $store = $cache->getStore();

            $stats = [
                'driver' => config('cache.default'),
                'size' => 0,
                'hits' => 0,
                'misses' => 0,
                'server_version' => null,
            ];

            if ($store instanceof \Illuminate\Cache\RedisStore) {
                try {
                    $redis = $store->connection();
                    $info = $redis->info();
                    // phpredis returns a flat array; predis groups fields by section
                    $stats['hits'] = (int) ($info['keyspace_hits'] ?? $info['Stats']['keyspace_hits'] ?? 0);
                    $stats['misses'] = (int) ($info['keyspace_misses'] ?? $info['Stats']['keyspace_misses'] ?? 0);
                    // DBSIZE counts keys in the database the cache connection has
                    // selected (REDIS_CACHE_DB, usually 1), for phpredis and predis alike.
                    $stats['size'] = (int) $redis->dbsize();
                    $stats['server_version'] = self::redisVersion($info);
                } catch (\Throwable $e) {
                    // Redis stats not available
                }
            }

            return $stats;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get cache stats', $e);
            return ['driver' => 'unknown', 'size' => 0, 'hits' => 0, 'misses' => 0, 'server_version' => null];
        }
    }

    /**
     * The server version from Redis INFO: phpredis returns a flat array,
     * predis groups fields by section. Valkey reports redis_version too.
     */
    public static function redisVersion(mixed $info): ?string
    {
        if (!is_array($info)) {
            return null;
        }

        $version = $info['redis_version'] ?? $info['Server']['redis_version'] ?? null;

        return is_string($version) && trim($version) !== '' ? trim($version) : null;
    }
}
