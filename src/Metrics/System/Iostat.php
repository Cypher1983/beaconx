<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Reads disk I/O from the output of `iostat -dx`: a header line starting
 * with "Device" (or "Device:" in older sysstat), then one line per device.
 *
 * Column order differs between sysstat versions, so r/s and w/s are found by
 * their header names. Run iostat with LC_ALL=C so the decimal separator is a
 * dot.
 */
class Iostat
{
    /**
     * Whole disks: SCSI/SATA, virtio and Xen disks (sda, vdb, xvdc), NVMe
     * namespaces (nvme0n1) and SD/eMMC cards (mmcblk0). Partitions (sda1,
     * nvme0n1p1, mmcblk0p1) do not match, nor do RAID (md*), LVM (dm-*) and
     * loop devices, whose I/O is already counted on the disks beneath them.
     */
    private const WHOLE_DISK = '/^((sd|vd|xvd)[a-z]+|nvme\d+n\d+|mmcblk\d+)$/';

    /**
     * Reads and writes per second per whole disk.
     *
     * @return array<string, array{reads: float, writes: float}>
     */
    public static function devices(string $output): array
    {
        $devices = [];
        $header = null;

        foreach (explode("\n", $output) as $line) {
            $cols = preg_split('/\s+/', trim($line));

            if (str_starts_with($cols[0], 'Device')) {
                $header = $cols;
                continue;
            }

            if ($header === null || !preg_match(self::WHOLE_DISK, $cols[0])) {
                continue;
            }

            $r = array_search('r/s', $header, true);
            $w = array_search('w/s', $header, true);
            if ($r === false || $w === false || !isset($cols[$r], $cols[$w])) {
                continue;
            }

            $devices[$cols[0]] = ['reads' => (float) $cols[$r], 'writes' => (float) $cols[$w]];
        }

        return $devices;
    }
}
