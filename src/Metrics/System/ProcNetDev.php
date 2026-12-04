<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Reads network traffic from Linux's /proc/net/dev: two header lines, then
 * one line per interface with its counters since boot,
 *
 *   eth0: rx_bytes rx_packets ... (8 receive fields) tx_bytes tx_packets ...
 *
 * A large rx_bytes can run into the colon ("eth0:123456"), so lines are split
 * on the colon rather than on whitespace.
 */
class ProcNetDev
{
    /**
     * Interfaces that carry no traffic of their own: loopback, container and
     * VM bridges and their virtual ends, overlay networks and tunnels (whose
     * traffic is already counted on the interface they run over).
     */
    private const VIRTUAL_PREFIXES = [
        'lo', 'docker', 'veth', 'br-', 'virbr', 'vnet', 'cni', 'flannel',
        'cali', 'cilium', 'kube-', 'tun', 'tap', 'wg',
    ];

    /**
     * Bytes received and transmitted per interface, real interfaces only.
     *
     * An interface stacked on a real one (a bond on its members, a VLAN on
     * its parent, a bridge on its ports) is left out too: its traffic is
     * already counted on the interface it sits on.
     *
     * @param  array<string, list<string>>  $lowerDevices  from lowerDevices()
     * @return array<string, array{rx: int, tx: int}>
     */
    public static function interfaces(string $contents, array $lowerDevices = []): array
    {
        $interfaces = [];

        foreach (explode("\n", $contents) as $line) {
            if (!str_contains($line, ':')) {
                continue; // the two header lines
            }

            [$name, $counters] = explode(':', $line, 2);
            $name = trim($name);
            $fields = preg_split('/\s+/', trim($counters));

            if ($name === '' || count($fields) < 9 || self::isVirtual($name)) {
                continue;
            }

            $interfaces[$name] = ['rx' => (int) $fields[0], 'tx' => (int) $fields[8]];
        }

        // Checked against every real interface, stacked or not, so a VLAN on
        // a bond goes too, not just the bond
        $real = array_keys($interfaces);

        return array_filter(
            $interfaces,
            fn (string $name) => !array_intersect($lowerDevices[$name] ?? [], $real),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * The interfaces each interface sits on, from the lower_<name> links the
     * kernel keeps in /sys/class/net/<iface>/: a bond's members, a VLAN's
     * parent, a bridge's ports. Empty where /sys/class/net cannot be read.
     *
     * @return array<string, list<string>>
     */
    public static function lowerDevices(string $sysClassNet = '/sys/class/net'): array
    {
        $lowerDevices = [];

        foreach (glob(rtrim($sysClassNet, '/') . '/*/lower_*') ?: [] as $link) {
            $lowerDevices[basename(dirname($link))][] = substr(basename($link), strlen('lower_'));
        }

        return $lowerDevices;
    }

    private static function isVirtual(string $name): bool
    {
        foreach (self::VIRTUAL_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
