<?php

namespace WatchTowerX\BeaconX\Metrics\Composer;

/**
 * Reads composer.lock: its content-hash (which changes whenever the locked
 * packages do) and the production packages it installs ("packages"; the
 * "packages-dev" section never ships to production).
 */
class ComposerLock
{
    /** More than any application installs; a larger list is cut here */
    public const MAX_PACKAGES = 1000;

    /** As Composer limits a package name, vendor/package */
    private const NAME_PATTERN = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/';

    private const MAX_VERSION_LENGTH = 100;

    /**
     * The content hash and packages (sorted by name), or null when the
     * contents are not a composer.lock.
     *
     * @return array{content_hash: ?string, packages: list<array{name: string, version: string}>}|null
     */
    public static function parse(string $json): ?array
    {
        $lock = json_decode($json, true);
        if (!is_array($lock) || !isset($lock['packages']) || !is_array($lock['packages'])) {
            return null;
        }

        $packages = [];
        foreach ($lock['packages'] as $package) {
            $name = is_array($package) ? ($package['name'] ?? null) : null;
            $version = is_array($package) ? ($package['version'] ?? null) : null;

            if (is_string($name) && preg_match(self::NAME_PATTERN, $name) === 1
                && is_string($version) && $version !== '' && strlen($version) <= self::MAX_VERSION_LENGTH) {
                $packages[$name] = ['name' => $name, 'version' => $version];
            }
        }
        ksort($packages);

        $hash = $lock['content-hash'] ?? null;

        return [
            'content_hash' => is_string($hash) && preg_match('/^[a-f0-9]{32}$/', $hash) === 1 ? $hash : null,
            'packages' => array_slice(array_values($packages), 0, self::MAX_PACKAGES),
        ];
    }
}
