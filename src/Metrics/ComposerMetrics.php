<?php

namespace WatchTowerX\BeaconX\Metrics;

use Illuminate\Support\Facades\Cache;
use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;
use WatchTowerX\BeaconX\Metrics\Composer\ComposerLock;

/**
 * The application's installed Composer packages, for the hub to check against
 * security advisories. The lock file's content hash goes with every report;
 * the package list only when the hash changed since the hub last accepted it,
 * or once a day, so most reports stay small.
 */
class ComposerMetrics
{
    use LogsThrottledWarnings;

    /** Send the full list at least this often, in case the hub missed it */
    private const RESEND_AFTER_HOURS = 24;

    private const SENT_KEY_PREFIX = 'beaconx:composer:sent:';

    public function collect(): array
    {
        try {
            $path = self::lockPath();
            $contents = is_readable($path) ? @file_get_contents($path) : false;
            $lock = $contents === false ? null : ComposerLock::parse($contents);

            if ($lock === null) {
                return ['content_hash' => null, 'packages' => null];
            }

            $sent = $lock['content_hash'] !== null && self::lastSentHash() === $lock['content_hash'];

            return ['content_hash' => $lock['content_hash'], 'packages' => $sent ? null : $lock['packages']];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read composer.lock', $e);
            return ['content_hash' => null, 'packages' => null];
        }
    }

    /**
     * Remembers that the hub accepted the package list of this content hash.
     * Called by beacon:transmit after a successful report that carried it.
     */
    public static function markSent(string $contentHash): void
    {
        try {
            Cache::put(self::sentKey(), $contentHash, now()->addHours(self::RESEND_AFTER_HOURS));
        } catch (\Throwable $e) {
            // Without a cache the list is simply sent with every report
        }
    }

    public static function lockPath(): string
    {
        return config('beacon.composer_lock') ?: base_path('composer.lock');
    }

    private static function lastSentHash(): ?string
    {
        try {
            $hash = Cache::get(self::sentKey());
            return is_string($hash) ? $hash : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Per lock file, so applications sharing a cache keep apart */
    private static function sentKey(): string
    {
        return self::SENT_KEY_PREFIX . md5(self::lockPath());
    }
}
