<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Reads the listening TCP sockets from Linux's /proc/net/tcp and
 * /proc/net/tcp6. Each socket is a line whose local address is hex in the
 * kernel's byte order and whose state 0A is LISTEN:
 *
 *   sl  local_address rem_address   st tx_queue rx_queue ...
 *    0: 00000000:0050 00000000:0000 0A 00000000:00000000 ...
 *
 * Sockets bound to loopback are left out: only what another host could reach
 * matters. No root and no shell are needed, but the program behind a port is
 * not known.
 */
class ProcNetTcp
{
    /** More are reported as this many: a server listens on a few ports */
    public const MAX_PORTS = 200;

    private const LISTEN = '0A';

    private const IPV4_HEX_LENGTH = 8;

    private const IPV6_HEX_LENGTH = 32;

    /** Bytes in each 32-bit word the kernel writes in its own order */
    private const WORD_BYTES = 4;

    /** The socket tables under a root ("" for the real one; tests pass a temp dir) */
    private const TABLES = ['/proc/net/tcp', '/proc/net/tcp6'];

    /**
     * The non-loopback listening sockets of this host, or null where no
     * socket table can be read (Windows, or /proc not mounted).
     *
     * @return list<array{address: string, port: int}>|null
     */
    public static function readUnder(string $root = ''): ?array
    {
        $contents = [];

        foreach (self::TABLES as $table) {
            $path = $root . $table;
            $content = is_readable($path) ? @file_get_contents($path) : false;

            if (is_string($content)) {
                $contents[] = $content;
            }
        }

        return $contents === [] ? null : self::listening(...$contents);
    }

    /**
     * The non-loopback listening sockets in one or more /proc/net/tcp* files'
     * contents, as {address, port}, unique, sorted by port then address.
     *
     * @return list<array{address: string, port: int}>
     */
    public static function listening(string ...$contents): array
    {
        $sockets = [];

        foreach ($contents as $content) {
            foreach (preg_split('/\R/', $content) ?: [] as $line) {
                $socket = self::listeningSocket($line);

                if ($socket !== null) {
                    $sockets["{$socket['port']}|{$socket['address']}"] = $socket;
                }
            }
        }

        $sockets = array_values($sockets);
        usort($sockets, fn (array $a, array $b) => [$a['port'], $a['address']] <=> [$b['port'], $b['address']]);

        return array_slice($sockets, 0, self::MAX_PORTS);
    }

    /**
     * @return array{address: string, port: int}|null
     */
    private static function listeningSocket(string $line): ?array
    {
        $fields = preg_split('/\s+/', trim($line));

        if (!is_array($fields) || count($fields) < 4 || $fields[3] !== self::LISTEN
            || preg_match('/^([0-9A-Fa-f]+):([0-9A-Fa-f]{4})$/', $fields[1], $match) !== 1) {
            return null;
        }

        $address = self::address($match[1]);

        if ($address === null || self::isLoopback($address)) {
            return null;
        }

        return ['address' => $address, 'port' => (int) hexdec($match[2])];
    }

    /** The kernel's hex address as text: "0100007F" is 127.0.0.1 */
    public static function address(string $hex): ?string
    {
        if ((strlen($hex) !== self::IPV4_HEX_LENGTH && strlen($hex) !== self::IPV6_HEX_LENGTH)
            || preg_match('/^[0-9A-Fa-f]+$/', $hex) !== 1) {
            return null;
        }

        $bytes = hex2bin($hex);
        if ($bytes === false) {
            return null;
        }

        // Each 32-bit word is in the host's (little-endian) byte order
        $network = implode('', array_map('strrev', str_split($bytes, self::WORD_BYTES)));
        $address = inet_ntop($network);

        return $address === false ? null : $address;
    }

    private static function isLoopback(string $address): bool
    {
        $address = strtolower($address);

        return str_starts_with($address, '127.') || $address === '::1' || str_starts_with($address, '::ffff:127.');
    }
}
