<?php

namespace unraid\plugins\AppdataBackup;

/**
 * Checksums of a backup set, so it can be checked again later without its source data
 */
class ABIntegrity {

    const FILE = 'checksums.sha256';

    /**
     * @var array Archives that get no checksum: their container has verification off, or tar failed (an ignored container error, VM meta, extra files); and a script's copy of one named after it
     */
    public static array $unverified = [];

    /** @var string|null The set this run writes, once its folder exists */
    private static ?string $set = null;

    /** @var array Names this run wrote into the set: only these and $fromScripts get checksums and are flushed */
    private static array $written = [];

    /** @var array Names that appeared in the set while a user's script ran: the set's own too, but one that is gone by the flush is no error */
    private static array $fromScripts = [];

    /** @var array Names this run wrote that went while a user's script ran: lostWarning() decides, just before the flush, whether something took their place */
    private static array $lost = [];

    /** Called once this run has made its set's folder */
    public static function start(string $set) {
        self::$set = $set;
    }

    /** Records the files this run wrote into its set; a path with no file (a tar that failed before making its archive) is skipped */
    public static function wrote(string ...$paths) {
        foreach (array_filter($paths, 'is_file') as $path) {
            self::$written[] = basename($path);
        }
    }

    /** Runs a user's script, which may change the set (e.g. encrypt an archive): what appears there meanwhile is the set's own, what goes is no longer */
    public static function whileScript(callable $run) {
        $before = self::names();
        $run();
        $after = self::names();
        if ($before === null || $after === null) {
            return;
        }
        $added   = array_diff($after, $before);
        $removed = array_diff($before, $after);
        array_push(self::$unverified, ...array_filter($added, fn($name) => self::copyOf($name, self::$unverified))); // moved or copied
        array_push(self::$lost, ...array_intersect($removed, self::$written));
        self::$written     = array_values(array_diff(self::$written, $removed));
        self::$fromScripts = array_values(array_diff(array_merge(self::$fromScripts, $added), $removed));
        if ($removed) {
            ABHelper::backupLog("Removed from the set while a script ran: " . implode(', ', $removed));
        }
    }

    /** Whether $name is a copy of one of $sources: named after it, as bravo.tar.enc after bravo.tar */
    private static function copyOf(string $name, array $sources): bool {
        foreach ($sources as $source) {
            if (str_starts_with($name, $source)) {
                return true;
            }
        }
        return false;
    }

    /** The warning that names the files this run wrote that went while a script ran and have nothing named after them in the set now, or '' */
    public static function lostWarning(): string {
        $removed = array_unique(self::$lost);
        $names   = $removed ? self::names() : [];
        if ($names === null) {
            return "Cannot list " . self::$set . ", so it cannot be checked whether anything took the place of these files this backup wrote, removed while a user's script ran: " . implode(', ', $removed);
        }
        $lost = array_filter($removed, fn($gone) => !array_filter($names, fn($name) => self::copyOf($name, [$gone])));
        return $lost ? "Files this backup wrote were removed while a user's script ran, and nothing named after them is in the set now, so this backup has no copy of: " . implode(', ', $lost) : '';
    }

    /** The warning that names the files in the set this run did not write, or '' when there are none */
    public static function foreignWarning(): string {
        $names = self::names();
        if ($names === null) {
            return "Cannot list " . self::$set . ", so files that another program put there cannot be named";
        }
        $foreign = array_values(array_diff($names, self::own(), [self::FILE]));
        if (!$foreign) {
            return '';
        }
        return "Another program wrote into this backup's folder during the run. Not written by this backup, so left out of its checksums and its flush to disk: "
            . ABHelper::firstOf($foreign, 5);
    }

    /** What to flush: the set's own files that are still there, FILE and the set's folder. One this run wrote that is gone fails the run, as the set lacks it */
    public static function flushList(): array {
        $missing = array_values(array_filter(array_unique(self::$written), fn($name) => !file_exists(self::$set . "/$name")));
        if ($missing) {
            ABHelper::backupLog("This backup wrote these files into " . self::$set . ", but something removed them during the run: " . implode(', ', $missing), ABHelper::LOGLEVEL_ERR);
            ABHelper::$errorOccured = true;
        }
        $paths = array_filter(array_map(fn($name) => self::$set . "/$name", self::own()), 'file_exists');
        return array_merge($paths, array_filter([self::$set . '/' . self::FILE], 'is_file'), [self::$set]);
    }

    /** The names of the set's own files: what this run wrote and what its scripts added */
    private static function own(): array {
        return array_values(array_unique(array_merge(self::$written, self::$fromScripts)));
    }

    /** Every name in the set, dot files too (rsync's temporary files start with a dot), or null when it cannot be listed or there is no set yet */
    private static function names(): ?array {
        $names = self::$set === null ? false : @scandir(self::$set);
        return $names === false ? null : array_values(array_diff($names, ['.', '..']));
    }

    /**
     * Writes FILE into the set, in sha256sum -c format, for the set's own plain files except the unverified ones
     * @return void
     */
    public static function writeChecksums() {
        $timer = time();
        $lines = [];
        foreach (self::own() as $name) {
            if (ABHelper::abortRequested()) {
                return;
            }
            $file = self::$set . "/$name";
            // verifySet() refuses links; sha256sum escapes names with a backslash or newline, so those are left out to keep the file valid.
            if (!is_file($file) || is_link($file) || $name === self::FILE || in_array($name, self::$unverified) || strpbrk($name, "\\\n") !== false) {
                continue;
            }
            $hash = hash_file('sha256', $file);
            if ($hash === false) {
                ABHelper::backupLog("Cannot read $name to write its checksum!", ABHelper::LOGLEVEL_ERR);
                ABHelper::$errorOccured = true;
                continue;
            }
            $lines[$name] = "$hash  $name";
        }
        // a file that went while the others were hashed is not flushed (flushList), so it is not listed either
        $lines   = array_filter($lines, fn($name) => file_exists(self::$set . "/$name"), ARRAY_FILTER_USE_KEY);
        $content = implode("\n", $lines) . "\n";
        if (($why = ABCause::of(fn() => file_put_contents(self::$set . '/' . self::FILE, $content) === strlen($content))) !== null) {
            ABHelper::backupLog("Writing " . self::FILE . " into " . self::$set . " failed: $why", ABHelper::LOGLEVEL_ERR);
            ABHelper::$errorOccured = true;
            return;
        }
        ABHelper::backupLog("Checksums written for " . count($lines) . " files (took " . ABHelper::took(time() - $timer) . ")");
    }

    /**
     * Checks the files of $set against its FILE; false on a mismatch, a missing file or no FILE
     * @param string $set
     * @return bool
     */
    public static function verifySet($set) {
        $real = realpath($set);
        if ($real === false || !is_dir($real) || !preg_match('/^ab_\d{8}_\d{6}$/', basename($real))) {
            ABHelper::backupLog("'$set' is not a backup set!", ABHelper::LOGLEVEL_ERR);
            return false;
        }
        $manifest = $real . '/' . self::FILE;
        // file() reads it whole: a symlinked or oversized list could point outside the set or exhaust memory
        if (is_link($manifest) || (is_file($manifest) && filesize($manifest) > 1048576)) {
            ABHelper::backupLog(self::FILE . " in $real is not a plain checksum list, so it cannot be checked!", ABHelper::LOGLEVEL_ERR);
            return false;
        }
        $list = @file($manifest, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$list) {
            $why = $list !== false ? 'lists no files' : (file_exists($manifest) ? 'cannot be read' : null);
            ABHelper::backupLog($why ? self::FILE . " in $real $why, so it cannot be checked." : "$real has no " . self::FILE . ", so it cannot be checked. Backups get one from this plugin version on.", ABHelper::LOGLEVEL_ERR);
            return false;
        }

        ABHelper::backupLog("Checking " . count($list) . " files in $real...");
        $timer  = time();
        $failed = 0;
        $listed = [];
        foreach ($list as $line) {
            if (ABHelper::abortRequested()) {
                ABHelper::backupLog("Check cancelled!", ABHelper::LOGLEVEL_WARN);
                return false;
            }
            // Plain names and no symlinks, so an edited list cannot point outside the set
            if (!preg_match('/^([0-9a-f]{64}) [ *]([^\/]+)$/', $line, $match)) {
                ABHelper::backupLog("Unreadable line in " . self::FILE . ": $line", ABHelper::LOGLEVEL_WARN);
                $failed++;
                continue;
            }
            $listed[] = $match[2];
            if (is_link($real . '/' . $match[2]) || !is_file($real . '/' . $match[2])) {
                ABHelper::backupLog("{$match[2]} is missing or not a plain file!", ABHelper::LOGLEVEL_WARN);
                $failed++;
            } elseif (hash_file('sha256', $real . '/' . $match[2]) !== $match[1]) {
                ABHelper::backupLog("{$match[2]} does not match its checksum!", ABHelper::LOGLEVEL_WARN);
                $failed++;
            } else {
                ABHelper::backupLog("{$match[2]} OK", ABHelper::LOGLEVEL_DEBUG);
            }
        }

        $unlisted = array_diff(array_map('basename', array_filter(glob(ABHelper::globQuote($real) . '/*') ?: [], fn($file) => is_file($file) && !is_link($file))), $listed, [self::FILE, 'backup.log', 'backup.debug.log', ABSettings::$settingsFile]);
        if ($unlisted) {
            ABHelper::backupLog("No checksum for: " . implode(', ', $unlisted) . " (verification off for their container, a failed tar, a file another program put there, or a changed list)");
        }
        $took = ABHelper::took(time() - $timer);
        if ($failed) {
            ABHelper::backupLog("$failed of " . count($list) . " files failed the check (took $took)!", ABHelper::LOGLEVEL_ERR);
            return false;
        }
        ABHelper::backupLog("All " . count($list) . " files match their checksums (took $took).");
        return true;
    }
}
