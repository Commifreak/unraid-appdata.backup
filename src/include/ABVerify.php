<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABHelper.php';

/** What a failed tar --diff points to, in plain words for the log */
class ABVerify {

    /** tar's own lines when it cannot read the archive back (tar names itself as it was started, e.g. /usr/bin/tar); a failing decompressor shows as "Child returned status" */
    const UNREADABLE = '~^\S*tar: (Skipping to next header|This does not look like a tar archive|Unexpected EOF in archive|Child returned status)~';

    /** dmesg lines that report a hardware fault, not the MCE and EDAC lines every boot prints */
    const KERNEL_FAULT = '/\[Hardware Error\]|\bEDAC MC\d+: \d+ [CU]E\b|Memory failure: /';

    /** Logs the cause $output points to, and the kernel's hardware errors to the debug log; $stopped: the container was stopped for its backup, so it did not write to what tar read */
    public static function explain(array $output, bool $stopped) {
        $hint = self::hint($output, $stopped);
        if ($hint !== '') {
            ABHelper::backupLog($hint); // info, not error: the failure line already sent the notification
        }
        ABHelper::backupLog(self::kernelErrors(), ABHelper::LOGLEVEL_DEBUG);
    }

    /** The cause tar --diff's $output points to, or '' for none */
    public static function hint(array $output, bool $stopped) {
        if (preg_grep(self::UNREADABLE, $output)) {
            return 'The archive is damaged: tar could not read it back intact. Files that change during a backup do not cause this. Check the server\'s memory (RAM) with Memtest86+, and the disks or share that hold the backups.';
        }
        if (!$stopped) {
            return ''; // a running container can rewrite a file within the second tar read it, keeping its time stamp
        }

        $found = [];
        foreach ($output as $line) {
            $at = strrpos($line, ': '); // the two messages counted hold no ': ', so the last one ends the name
            if ($at !== false) {
                $found[substr($line, 0, $at)][] = substr($line, $at + 2);
            }
        }
        $untouched = count(array_filter($found, fn($what) => in_array('Contents differ', $what, true) && !in_array('Mod time differs', $what, true)));
        if ($untouched === 0) {
            return '';
        }
        return ($untouched === 1 ? '1 file differs' : "$untouched files differ") . ' from the archive although size and time stamp are unchanged. A write almost always changes the time stamp, so the data was most likely damaged, for example by faulty memory (RAM): check it with Memtest86+. The other possible cause is a program that wrote to them in the same second they were read, such as a container that shares the folder.';
    }

    /** The debug log's line on the hardware errors in the kernel's log (the last 20), or what dmesg said when it failed */
    public static function kernelErrors() {
        $output = $code = null;
        exec('dmesg 2>&1', $output, $code);
        if ($code !== 0) {
            return "dmesg failed (exit $code), so the kernel's hardware errors are unknown: " . implode('; ', $output);
        }
        $faults = array_values(preg_grep(self::KERNEL_FAULT, $output));
        if (!$faults) {
            return 'Kernel hardware errors (dmesg): none';
        }
        return ABHelper::dump('Kernel hardware errors (dmesg, last ' . min(20, count($faults)) . ' of ' . count($faults) . ')', array_slice($faults, -20));
    }
}
