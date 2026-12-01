<?php

namespace unraid\plugins\AppdataBackup;

/**
 * Checksums of a backup set, so it can be checked again later without its source data
 */
class ABIntegrity {

    const FILE = 'checksums.sha256';

    /**
     * @var array Archives that get no checksum: their container has verification off, or tar failed (an ignored container error, VM meta, extra files)
     */
    public static array $unverified = [];

    /** @var string|null The set this run writes, once its folder exists */
    private static ?string $set = null;

    /** @var array Names in the set that this run wrote, or that its scripts added: only these get checksums and are flushed */
    private static array $written = [];

    /** Called once this run has made its set's folder */
    public static function start(string $set) {
        self::$set = $set;
    }

    /** Records files this run wrote into its set */
    public static function wrote(string ...$paths) {
        foreach ($paths as $path) {
            self::$written[] = basename($path);
        }
    }

    /** Runs a user's script given $args. One given the set's path may change the set (e.g. encrypt an archive): what it adds or removes there counts as the set's own */
    public static function whileScript(array $args, callable $run) {
        $before = in_array(self::$set, $args, true) ? self::names() : null;
        $run();
        $after = $before === null ? null : self::names();
        if ($before !== null && $after !== null) {
            self::$written = array_values(array_diff(array_merge(self::$written, array_diff($after, $before)), array_diff($before, $after)));
        }
    }

    /** The warning that names the files in the set this run did not write, or '' when there are none */
    public static function foreignWarning(): string {
        $names = self::names();
        if ($names === null) {
            return "Cannot list " . self::$set . ", so files that another program put there cannot be named";
        }
        $foreign = array_values(array_diff($names, self::$written, [self::FILE]));
        if (!$foreign) {
            return '';
        }
        return "Another program wrote into this backup's folder during the run. Not written by this backup, so left out of its checksums and its flush to disk: "
            . implode(', ', array_slice($foreign, 0, 5)) . (count($foreign) > 5 ? ' and ' . (count($foreign) - 5) . ' more' : '');
    }

    /** What to flush: the files this run wrote, FILE and the set's folder. A written file that is gone fails the run, as the set lacks it */
    public static function flushList(): array {
        $paths   = array_map(fn($name) => self::$set . "/$name", array_values(array_unique(self::$written)));
        $missing = array_filter($paths, fn($path) => !file_exists($path));
        if ($missing) {
            ABHelper::backupLog("This backup wrote these files into " . self::$set . ", but something removed them during the run: " . implode(', ', array_map('basename', $missing)), ABHelper::LOGLEVEL_ERR);
            ABHelper::$errorOccured = true;
        }
        return array_merge(array_diff($paths, $missing), array_filter([self::$set . '/' . self::FILE], 'is_file'), [self::$set]);
    }

    /** Every name in the set, dot files too (rsync's temporary files start with a dot), or null when it cannot be listed or there is no set yet */
    private static function names(): ?array {
        $names = self::$set === null ? false : @scandir(self::$set);
        return $names === false ? null : array_values(array_diff($names, ['.', '..']));
    }

    /**
     * Writes FILE into the set, in sha256sum -c format, for the files this run wrote except the unverified ones
     * @return void
     */
    public static function writeChecksums() {
        $timer = time();
        $lines = [];
        foreach (array_unique(self::$written) as $name) {
            if (ABHelper::abortRequested()) {
                return;
            }
            $file = self::$set . "/$name";
            // sha256sum escapes names with a backslash or newline, so those are left out to keep the file valid. flushList() reports a file that is gone.
            if (!is_file($file) || $name === self::FILE || in_array($name, self::$unverified) || strpbrk($name, "\\\n") !== false) {
                continue;
            }
            $hash = hash_file('sha256', $file);
            if ($hash === false) {
                ABHelper::backupLog("Cannot read $name to write its checksum!", ABHelper::LOGLEVEL_ERR);
                ABHelper::$errorOccured = true;
                continue;
            }
            $lines[] = "$hash  $name";
        }
        $content = implode("\n", $lines) . "\n";
        if (file_put_contents(self::$set . '/' . self::FILE, $content) !== strlen($content)) {
            ABHelper::backupLog("Writing " . self::FILE . " failed!", ABHelper::LOGLEVEL_ERR);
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

        $unlisted = array_diff(array_map('basename', array_filter(glob(ABHelper::globQuote($real) . '/*') ?: [], 'is_file')), $listed, [self::FILE, 'backup.log', 'backup.debug.log', ABSettings::$settingsFile]);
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
