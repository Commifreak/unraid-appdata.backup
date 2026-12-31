<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABHelper.php';

/** Why something failed, in a few words for the log */
class ABCause {

    /** Info-ZIP's exit codes with a cause to name. 14 is "write error" in its manual, but zip 3.0 also ends with it when a read fails, and here it writes to a pipe */
    const ZIP_CODES = [
        4  => 'zip ran out of memory (zip code 4)',
        11 => 'zip could not read a file on the flash drive (zip code 11)',
        14 => 'zip could not read a file on the flash drive (zip code 14)',
        18 => 'zip could not open a file on the flash drive (zip code 18)',
    ];

    /** The ZIP_CODES of a failed read */
    private const ZIP_READ_FAILED = [11, 14];

    /** Runs $call, a file operation that returns false when it fails; null when it worked, else PHP's reason */
    public static function of(callable $call): ?string {
        error_clear_last();
        if (@$call() !== false) { // @: the run's own error handler would keep the reason from error_get_last()
            return null;
        }
        return preg_replace('/^\w+\(\): /', '', error_get_last()['message'] ?? 'PHP gave no reason; is the disk or share full?');
    }

    /** Copies $from to the new file $to and removes the part copy a full disk leaves; null when it worked, else PHP's reason */
    public static function copy(string $from, string $to): ?string {
        $why = self::of(fn() => copy($from, $to));
        if ($why !== null) {
            @unlink($to);
        }
        return $why;
    }

    /** Why a run cannot use $path as its destination (ABHelper::destinationUsable) */
    public static function destination(string $path): string {
        return match (true) {
            is_dir($path)      => "The destination '$path' is not writeable! Is its disk or share read-only?",
            file_exists($path) => "The destination '$path' is a file, not a folder! Pick a folder.",
            default            => "The destination folder '$path' cannot be found! Create it, or check that its disk or share is mounted.",
        };
    }

    /** Warns when $path is in memory, as a mount point's folder is while nothing is mounted there */
    public static function warnIfMemory(string $path): void {
        if (in_array(ABSnapshot::fsType($path), ['tmpfs', 'ramfs'], true)) {
            ABHelper::backupLog("'$path' is in the server's memory (RAM), not on a disk: what is saved there is lost at a restart. Is its disk or share mounted?", ABHelper::LOGLEVEL_WARN);
            sleep(1); // Unraid's notify drops a second notification of the same event within the same second
        }
    }

    /** Why Unraid's flash backup script ended with $code, closed with "!", and what to check after a failed read; call it before deleting the partial zip, which frees space in $destination */
    public static function flash(int $code, string $destination): string {
        if ($code === 255) { // PHP's own code, not zip's: it passes the zip on
            return "the flash backup script stopped early (code 255), as it does when $destination is full (" . self::room($destination) . ')!';
        }
        return (self::ZIP_CODES[$code] ?? "the flash backup script returned $code") . '!'
            . (in_array($code, self::ZIP_READ_FAILED, true) ? ' The drive may be failing: check the syslog for errors on the flash drive before you restart the server.' : '');
    }

    /** The free space of the disk or share that holds $path */
    public static function room(string $path): string {
        $free = @disk_free_space($path);
        return $free === false ? 'free space unknown' : ABHelper::bytes($free) . ' free there';
    }

    /** The error Docker keeps from $name's last failed start, as a sentence to append; '' when it has none */
    public static function dockerStart(string $name): string {
        global $dockerClient;
        $said = trim((string)($dockerClient->getContainerDetails($name)['State']['Error'] ?? ''));
        return $said === '' ? '' : " Docker's last error for it: " . rtrim($said, '.') . '.';
    }
}
