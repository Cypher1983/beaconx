<?php

namespace WatchTowerX\BeaconX\Metrics\Npm;

/**
 * Reads package-lock.json: a hash of its contents (which changes whenever the
 * locked packages do) and the production packages it installs, leaving out
 * dev dependencies, which `npm ci --omit=dev` never installs. Reads the
 * "packages" map of lockfile versions 2 and 3, else the nested
 * "dependencies" of version 1.
 */
class NpmLock
{
    /** More than any application installs; a larger list is cut here */
    public const MAX_PACKAGES = 2000;

    /** As npm limits a package name, optionally scoped (legacy names may have capitals) */
    private const NAME_PATTERN = '/^(@[a-z0-9][a-z0-9._~-]*\/)?[a-z0-9._~-][a-z0-9._~-]*$/i';

    /** A registry version; git, file and URL dependencies have no advisories to match */
    private const VERSION_PATTERN = '/^\d+\.\d+\.\d+[0-9A-Za-z.+-]*$/';

    private const MAX_NAME_LENGTH = 214;

    private const MAX_VERSION_LENGTH = 100;

    private const MODULES_DIR = 'node_modules/';

    /**
     * The content hash and packages (sorted by name, then version; one entry
     * per installed name and version), or null when the contents are not a
     * package-lock.json.
     *
     * @return array{content_hash: string, packages: list<array{name: string, version: string}>}|null
     */
    public static function parse(string $json): ?array
    {
        $lock = json_decode($json, true);
        if (!is_array($lock) || !isset($lock['lockfileVersion'])) {
            return null;
        }

        $packages = [];

        if (isset($lock['packages']) && is_array($lock['packages'])) {
            self::fromPackages($lock['packages'], $packages);
        } elseif (isset($lock['dependencies']) && is_array($lock['dependencies'])) {
            self::fromDependencies($lock['dependencies'], $packages);
        } else {
            return null;
        }

        ksort($packages, SORT_STRING);

        return [
            'content_hash' => hash('sha256', $json),
            'packages' => array_slice(array_values($packages), 0, self::MAX_PACKAGES),
        ];
    }

    /**
     * Lockfile v2/v3: "node_modules/a" and "node_modules/a/node_modules/b"
     * keys, the root project under "".
     *
     * @param  array<mixed>  $entries
     * @param  array<string, array{name: string, version: string}>  $packages
     */
    private static function fromPackages(array $entries, array &$packages): void
    {
        foreach ($entries as $path => $entry) {
            $path = (string) $path;
            $at = strrpos($path, self::MODULES_DIR);

            if ($at === false || !is_array($entry) || self::isDev($entry) || ($entry['link'] ?? false) === true) {
                continue;
            }

            // An alias ("my-lodash": "npm:lodash@4") is installed as its real package
            $name = is_string($entry['name'] ?? null) ? $entry['name'] : substr($path, $at + strlen(self::MODULES_DIR));

            self::add($packages, $name, $entry['version'] ?? null);
        }
    }

    /**
     * Lockfile v1: { name: { version, dev, dependencies: { ... } } }.
     *
     * @param  array<mixed>  $dependencies
     * @param  array<string, array{name: string, version: string}>  $packages
     */
    private static function fromDependencies(array $dependencies, array &$packages): void
    {
        foreach ($dependencies as $name => $entry) {
            if (!is_array($entry) || self::isDev($entry)) {
                continue;
            }

            self::add($packages, (string) $name, $entry['version'] ?? null);

            if (isset($entry['dependencies']) && is_array($entry['dependencies'])) {
                self::fromDependencies($entry['dependencies'], $packages);
            }
        }
    }

    /** Dev, and optional only within the dev tree, never reach production */
    private static function isDev(array $entry): bool
    {
        return ($entry['dev'] ?? false) === true || ($entry['devOptional'] ?? false) === true;
    }

    /**
     * @param  array<string, array{name: string, version: string}>  $packages
     */
    private static function add(array &$packages, string $name, mixed $version): void
    {
        if (strlen($name) > self::MAX_NAME_LENGTH || preg_match(self::NAME_PATTERN, $name) !== 1
            || !is_string($version) || strlen($version) > self::MAX_VERSION_LENGTH
            || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            return;
        }

        $packages["{$name}\0{$version}"] = ['name' => $name, 'version' => $version];
    }
}
