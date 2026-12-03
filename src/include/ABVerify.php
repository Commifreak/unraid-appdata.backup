<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABHelper.php';

/** What a failed tar --diff points to, in plain words for the log */
class ABVerify {

    /** Lines that show the archive did not read back intact: tar's own (it names itself as started, e.g. /usr/bin/tar), gzip's and zstd's integrity errors.
        Not "Child returned status": a decompressor that fails for another reason, such as too little memory, prints it too */
    const UNREADABLE = '~^\S*tar: (Skipping to next header|This does not look like a tar archive|Unexpected EOF in archive)|^gzip: stdin: (invalid compressed data|unexpected end of file)|: (Decoding error \(\d+\) : (Data corruption detected|Restored data doesn\'t match checksum)|Read error \(\d+\) : premature end)~';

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
            return ''; // a running container can write to a file while tar reads it back, after tar checked its time stamp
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
        [$count, $it] = $untouched === 1 ? ['1 file differs', 'it'] : ["$untouched files differ", 'them'];
        return "$count from the archive, but tar found the same size and time stamp. Possible causes: damaged data, for example from faulty memory (RAM): check it with Memtest86+. Or a program wrote to $it while tar read $it back, or kept the old time stamp, such as a container that shares the folder.";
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
