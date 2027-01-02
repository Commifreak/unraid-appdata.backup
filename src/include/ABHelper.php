<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABSettings.php';
require_once __DIR__ . '/ABSnapshot.php';
require_once __DIR__ . '/ABIntegrity.php';
require_once __DIR__ . '/ABSteps.php';
require_once __DIR__ . '/ABVerify.php';
require_once __DIR__ . '/ABNetDeps.php';
require_once __DIR__ . '/ABTemplate.php';
require_once __DIR__ . '/ABUpdate.php';
require_once __DIR__ . '/ABCause.php';
require_once __DIR__ . '/ABCompose.php';
require_once __DIR__ . '/ABMounts.php';

/**
 * This is a helper class for some useful things
 */
class ABHelper {

    const LOGLEVEL_DEBUG = 'debug';
    const LOGLEVEL_INFO = 'info';
    const LOGLEVEL_WARN = 'warning';
    const LOGLEVEL_ERR = 'error';

    /** A container archive's extension; the rest of the file name is the container's name */
    const ARCHIVE_PATTERN = '/\.tar(\.gz|\.zst)?$/';

    /** The levels that end the script; @ cannot silence them */
    const FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /**
     * @var array Store some temporary data about containers, which should skipped during start routine
     */
    private static $skipStartContainers = [];
    /** @var array<string, bool> name => it keeps running during its backup (Skip stopping of container?), as stopContainer() found it */
    private static $leftRunning = [];

    private static $emojiLevels = [
        self::LOGLEVEL_INFO => 'ℹ️',
        self::LOGLEVEL_WARN => '⚠️',
        self::LOGLEVEL_ERR  => '❌'
    ];
    public static $errorOccured = false;

    /** Whether the run made a container's archive, and the names of the temporary containers that ended before their turn: ABRunList::noneBackedUp() */
    public static bool $archiveMade = false;
    public static array $endedBeforeTurn = [];
    private static array $currentContainerName = [];

    public static $targetLogLevel = '';

    /** Names the run in notifications, e.g. 'Extra schedule'; '' for the main schedule */
    public static string $runLabel = '';

    /** @var resource|null The run lock from claimRun(): the kernel drops it when this process ends, however it ends */
    private static $runLock = null;

    /** Containers this run stopped (an unreadable state counts) and has not started again, as name => true, for reportCrash() */
    private static array $stoppedByRun = [];

    /** Notes a run reports once at its end (reportRunNotes()) instead of once per container, as cause => [container => ['detail' => string, 'items' => [item => true]]] */
    private static array $runNotes = [];

    /** Per cause: the log line's lead, then the short notification's wording for one item and for several */
    const RUN_NOTES = [
        'exclusionOutside' => ['Exclusions outside every volume of their container exclude nothing; paths compare as text, so /mnt/user/... does not match a volume mapped as /mnt/cache/...', 'exclusion excludes nothing', 'exclusions exclude nothing'],
        'dockerVolume'     => ['Docker volumes are not folders on the host, so they are not backed up', 'Docker volume is not backed up', 'Docker volumes are not backed up'],
    ];

    /**
     * Logs a message to the system log
     * @param $string
     * @return void
     */
    public static function logger($string) {
        shell_exec("logger -t 'Appdata Backup' " . escapeshellarg($string));
    }

    /** A backup destination a run can write to: an existing, writeable folder, which the plugin never creates */
    public static function destinationUsable($path) {
        return $path !== '' && is_dir($path) && is_writable($path);
    }

    /**
     * The folder for a set started at $time in $destination, one second later per name already taken, failed or not.
     * A clock set back, e.g. at the end of daylight saving time, repeats a set's name, and a run must never write into another run's set.
     */
    public static function freeSetFolder($destination, \DateTime $time) {
        $time = clone $time;
        do {
            $folder = rtrim($destination, '/') . '/ab_' . $time->format('Ymd_His');
            $time->modify('+1 second');
        } while (file_exists($folder) || file_exists($folder . '-failed'));
        return $folder;
    }

    /**
     * Checks, if the Array is online
     * @return bool
     */
    public static function isArrayOnline() {
        $emhttpVars = parse_ini_file(ABSettings::$emhttpVars);
        if ($emhttpVars && $emhttpVars['fsState'] == 'Started') {
            return true;
        }
        return false;
    }

    /** Whether the Docker service runs, checked as Unraid's Docker page does */
    public static function isDockerRunning() {
        $pid = trim((string)@file_get_contents('/var/run/dockerd.pid'));
        return ctype_digit($pid) && is_dir("/proc/$pid");
    }

    /**
     * Takes care of every hook script execution
     * @param $script string
     * @return int|bool
     */
    public static function handlePrePostScript($script, ...$args) {
        if (empty($script)) {
            self::backupLog("No " . ($args[0] ?? '') . " script set", self::LOGLEVEL_DEBUG);
            return true;
        }

        if (file_exists($script)) {
            if (!is_executable($script)) {
                self::backupLog($script . ' is not executable! Skipping!', self::LOGLEVEL_ERR);
                return false;
            }

            $arguments = '';
            foreach ($args as $arg) {
                $arguments .= ' ' . escapeshellarg($arg);
            }

            $cmd = escapeshellarg($script) . " " . $arguments;

            $output = $resultcode = null;
            self::backupLog("Executing script $cmd...");
            ABIntegrity::whileScript(function () use ($cmd, &$output, &$resultcode) {
                exec($cmd, $output, $resultcode);
            });
            self::backupLog(self::dump($script . " CODE: " . $resultcode . ", output", $output), self::LOGLEVEL_DEBUG);
            self::backupLog("Script executed!");

            if ($resultcode != 0 && $resultcode != 2) {
                self::backupLog("$script did not return 0 (ok) or 2 (skip). It returned $resultcode!", self::LOGLEVEL_WARN);
            }
            return $resultcode;
        } else {
            self::backupLog($script . ' does not exist! Skipping!', self::LOGLEVEL_ERR);
            return false;
        }
    }

    /**
     * Logs something to the backup logfile
     * @param $level string
     * @param $msg string
     * @param $newLine bool
     * @param $skipDate bool
     * @param $notifyMessage string the notification's text when it should be shorter than the log line; '' sends the log line
     * @return void
     */
    public static function backupLog(string $msg, string $level = self::LOGLEVEL_INFO, bool $newLine = true, bool $skipDate = false, string $notifyMessage = '') {

        /**
         * Do not log, if the script is not running or the requesting pid is not the script pid
         */
        if (!self::scriptRunning() || self::scriptRunning() != getmypid()) {
            return;
        }

        $sectionString = '';
        foreach (self::$currentContainerName as $value) {
            if ((string)$value === '') {
                continue;
            }
            $sectionString .= "[$value]";
        }

        if (empty($sectionString)) {
            $sectionString = '[Main]';
        }

        $logLine = ($skipDate ? '' : "[" . date("d.m.Y H:i:s") . "][" . (self::$emojiLevels[$level] ?? $level) . "]$sectionString") . " $msg" . ($newLine ? "\n" : '');

        if ($level != self::LOGLEVEL_DEBUG) {
            file_put_contents(ABSettings::$tempFolder . '/' . ABSettings::$logfile, $logLine, FILE_APPEND);
        }
        file_put_contents(ABSettings::$tempFolder . '/' . ABSettings::$debugLogFile, $logLine, FILE_APPEND);

        if (!in_array(self::$targetLogLevel, [self::LOGLEVEL_INFO, self::LOGLEVEL_WARN, self::LOGLEVEL_ERR])) {
            return; // No notification wanted!
        }

        $notifyText = $sectionString . ' ' . ($notifyMessage !== '' ? $notifyMessage : $msg);
        if ($level == self::LOGLEVEL_ERR) { // Log errors always
            self::notify("[AppdataBackup] Error!", "Please check the backup log!", $notifyText, 'alert');
        }

        if ($level == self::LOGLEVEL_WARN && self::$targetLogLevel == self::LOGLEVEL_WARN) {
            self::notify("[AppdataBackup] Warning!", "Please check the backup log!", $notifyText, 'warning');
        }
    }

    /**
     * Send a message to the system notification system
     * @param $subject
     * @param $description
     * @param $message
     * @param $type
     * @return void
     */
    public static function notify($subject, $description, $message = "", $type = "normal") {
        if (self::$runLabel !== '') {
            $description = self::$runLabel . ': ' . $description;
        }
        $command = '/usr/local/emhttp/webGui/scripts/notify -e ' . escapeshellarg('Appdata Backup') . ' -s ' . escapeshellarg($subject) . ' -d ' . escapeshellarg($description) . ' -m ' . escapeshellarg($message) . ' -i ' . escapeshellarg($type) . ' -l ' . escapeshellarg(ABSettings::$mainPage);
        shell_exec($command);
    }

    /**
     * Stops a container, then runs the stopped-container script once it is down, unless Abort was clicked
     * @param $container array
     * @return bool false if it is not backed up; it then decides whether it gets started again
     */
    public static function stopContainer($container) {
        global $dockerClient, $abSettings;

        $containerSettings = $abSettings->getContainerSpecificSettings($container['Name']);

        // Refresh the current container state; an unreadable one gets the same treatment as a failed stop
        $name      = $container['Name'];
        $temporary = !empty($container['Temporary']); // from ABRunList
        $container = $dockerClient->getContainerDetails($name);
        if (self::isEnding($container) || ($temporary && self::isGone($container))) {
            self::backupLog("'$name' is a temporary container (docker run --rm) that is not running, so it is not backed up.");
            self::$skipStartContainers[] = self::$endedBeforeTurn[] = $name;
            return false;
        }
        if (!is_bool($container['State']['Running'] ?? null)) {
            self::backupLog("The state of '$name' cannot be read, so it is not backed up!", self::LOGLEVEL_ERR);
            self::$skipStartContainers[] = $name;
            self::$errorOccured = true;
            return false;
        }

        // Since ->getContainerDetails return the JSON as is (and ->getDockerContainers does not allow to filter for a single one), we have to apply "Trick 17".
        $container['Running'] = $container['State']['Running'];
        $container['Paused']  = $container['State']['Paused'];
        $container['Name']    = ltrim($container['Name'], '/');

        $running                  = $container['Running'] && !$container['Paused'];
        self::$leftRunning[$name] = $running && $containerSettings['dontStop'] == 'yes';
        if ($running) {
            self::backupLog("Stopping " . $container['Name'] . "... ", self::LOGLEVEL_INFO, false);

            if (self::$leftRunning[$name]) {
                self::backupLog("NOT stopping " . $container['Name'] . " because it should be backed up WITHOUT stopping!");
                self::$skipStartContainers[] = $container['Name'];
                if ($temporary) {
                    ABMounts::of($name); // kept for its backup: it may have ended by then
                }
                return true;
            }

            $stopped = self::stopRunning($container['Name']);
            if ($stopped === null) {
                self::backupLog("The state of '{$container['Name']}' cannot be read after the stop, so it is not backed up! It will be started again.", self::LOGLEVEL_ERR);
                self::$errorOccured = true;
                return false;
            }
            if (!$stopped) {
                self::backupLog("'{$container['Name']}' did not stop, so it is not backed up!", self::LOGLEVEL_ERR);
                self::$skipStartContainers[] = $container['Name'];
                self::$errorOccured = true;
                return false;
            }
        } else {
            self::$skipStartContainers[] = $container['Name'];
            $state                       = "Not started!";
            if ($container['Paused']) {
                $state = "Paused!";
            }
            self::backupLog("No stopping needed for {$container['Name']}: $state");
        }
        if (!$container['Paused'] && !self::abortRequested()) { // the fresh state: a pre-backup or pre-container script may have stopped it; Abort is the caller's to handle
            self::handlePrePostScript($abSettings->stoppedContainerScript, 'stopped-container', $container['Name']);
        }
        return true;
    }

    /**
     * Stops a running container, with 'docker stop' as the fallback; also used by the restore
     * @return bool|null true once a fresh state read says it is stopped, false while it still runs, null when that read fails
     */
    public static function stopRunning($name) {
        global $dockerClient;

        // DockerClient's stop waits up to DOCKER_TIMEOUT on a socket that PHP drops after default_socket_timeout
        ini_set('default_socket_timeout', (string)max((int)ini_get('default_socket_timeout'), (int)($GLOBALS['dockercfg']['DOCKER_TIMEOUT'] ?? 10) + 30));
        $stopTimer      = time();
        $dockerStopCode = $dockerClient->stopContainer($name);
        if ($dockerStopCode != 1) {
            self::backupLog("Error while stopping container '" . $name . "'! Code: " . $dockerStopCode . " - trying 'docker stop' method", self::LOGLEVEL_WARN, true, true);
            $out = $code = null;
            exec("docker stop " . escapeshellarg($name) . " -t 30 2>&1", $out, $code);
            if ($code == 0) {
                self::backupLog("That _seemed_ to work.");
            } else {
                self::backupLog("docker stop variant was unsuccessful as well when stopping '" . $name. "'! Docker said: " . implode(', ', $out), self::LOGLEVEL_ERR);
            }
        } else {
            self::backupLog("done! (took " . (time() - $stopTimer) . " seconds)", self::LOGLEVEL_INFO, true, true);
        }

        // Either stop method can report wrongly, so a fresh state read decides
        $running = $dockerClient->getContainerDetails($name)['State']['Running'] ?? null;
        if ($running !== true) {
            self::$stoppedByRun[$name] = true;
        }
        return is_bool($running) ? !$running : null;
    }

    /** True while $name is stopped by this run and not started again */
    public static function isStoppedByRun(string $name): bool {
        return isset(self::$stoppedByRun[$name]);
    }

    /** True when Docker's inspect ($details, from getContainerDetails) says it has no such container: Docker's 404, never a failed read */
    public static function isGone($details): bool {
        return str_starts_with((string)($details['message'] ?? ''), 'No such container');
    }

    /** True when Docker's inspect ($details) is of a temporary container (docker run --rm) that does not run: Docker still lists one for a moment while it deletes it */
    public static function isEnding($details): bool {
        return !empty($details['HostConfig']['AutoRemove']) && ($details['State']['Running'] ?? null) === false;
    }

    /** Docker's inspect of $name (or an Id); null when Docker has no such container, false when it could not be read */
    public static function inspect(string $name): array|false|null {
        global $dockerClient;
        $ct = $dockerClient->getContainerDetails($name);
        if (isset($ct['Id'])) {
            return $ct;
        }
        return self::isGone($ct) ? null : false;
    }

    /**
     * Starts a container
     * @param $container array
     * @return bool false when it did not start: after the retries, or held back by ABNetDeps::holdStart (the container whose network it uses did not start, or its rebuild failed)
     */
    public static function startContainer($container) {
        if (in_array($container['Name'], self::$skipStartContainers)) {
            self::backupLog("Not starting " . $container['Name'] . ": this backup did not stop it.");
            return true;
        }
        if (($held = ABNetDeps::holdStart($container)) !== null) {
            return $held;
        }
        $started = self::startWithRetries($container);
        ABNetDeps::afterStart($container['Name'], $started === true);
        return $started !== false;
    }

    /** startContainer's Docker start, up to 3 tries, then its autostart delay; null when Docker no longer has the container (no delay then) */
    private static function startWithRetries(array $container): ?bool {
        global $dockerClient;

        $dockerContainerStarted = false;
        $dockerStartTry         = 1;
        $delay                  = self::autostartDelay($container['Name']);

        do {
            self::backupLog("Starting {$container['Name']}... (try #$dockerStartTry) ", self::LOGLEVEL_INFO, false);
            $dockerStartCode = $dockerClient->startContainer($container['Name']);
            if ($dockerStartCode != 1) {
                if ($dockerStartCode == "Container already started") {
                    self::backupLog("Hmm - container is already started!", self::LOGLEVEL_WARN, true, true);
                    $nowRunning = $dockerClient->getDockerContainers();
                    foreach ($nowRunning as $nowRunningContainer) {
                        if ($nowRunningContainer["Name"] == $container['Name']) {
                            self::backupLog(self::dump('AFTER backing up container status', $nowRunningContainer), self::LOGLEVEL_DEBUG);
                        }
                    }
                    $dockerContainerStarted = true;
                    continue;
                }

                $missing = str_contains($dockerStartCode, "No such container");
                if ($missing && self::isGone($dockerClient->getContainerDetails($container['Name']))) { // an older Docker may say it of the network container
                    self::backupLog("Container '" . $container['Name'] . "' has been removed - not starting it.", self::LOGLEVEL_INFO, true, true);
                    return null;
                }

                $why = ABNetDeps::startFailure($container['Name'], (string)$dockerStartCode) ?? "Code: " . $dockerStartCode; // Unraid's text for Docker's 409 here is 'Image can not be deleted'
                self::backupLog("Container '" . $container['Name'] . "' did not start! - " . $why, self::LOGLEVEL_WARN, true, true);
                if ($dockerStartTry < 3 && !$missing) { // a 404 here names the network container: a retry cannot bring it back
                    $dockerStartTry++;
                    sleep(5);
                } else {
                    self::backupLog("Container '" . $container['Name'] . "' did not start" . ($missing ? '' : ' after multiple tries') . ", skipping." . (ABCause::dockerStart($container['Name']) ?: ' More info in debug log'), self::LOGLEVEL_ERR);
                    $output = null;
                    exec("docker ps -a", $output);
                    self::backupLog(self::dump('docker ps -a', $output), self::LOGLEVEL_DEBUG);
                    break; // Exit do-while
                }
            } else {
                self::backupLog("done!", self::LOGLEVEL_INFO, true, true);
                $dockerContainerStarted = true;
            }
        } while (!$dockerContainerStarted);
        if ($dockerContainerStarted) {
            unset(self::$stoppedByRun[$container['Name']]); // before the delay, so a crash in it does not list a started container
        }
        if ($delay) {
            self::backupLog("The container has a delay set, waiting $delay seconds before carrying on");
            sleep($delay);
        } else {
            // Sleep 2 seconds in general
            sleep(2);
        }
        return $dockerContainerStarted;
    }

    /** Seconds Unraid's autostart waits after starting $name, which the run waits too */
    public static function autostartDelay(string $name): int {
        // @todo: Some kind of caching?
        if (!file_exists(ABSettings::$unraidAutostartFile) || !($autostart = file(ABSettings::$unraidAutostartFile))) {
            self::backupLog("Docker autostart file is NOT present!", self::LOGLEVEL_DEBUG);
            return 0;
        }
        foreach ($autostart as $autostartLine) {
            $line = explode(" ", trim($autostartLine));
            if ($line[0] == $name && isset($line[1])) {
                if (is_numeric($line[1]) && $line[1] >= 0) { // the Docker tab saves -1 as typed; sleep(-1) throws
                    return (int)$line[1];
                }
                self::backupLog("Ignoring non-numeric or negative autostart delay '{$line[1]}' for $name", self::LOGLEVEL_WARN);
                return 0;
            }
        }
        return 0;
    }

    /**
     * Container names in the order the Docker tab shows them, which is the one start order Unraid defines.
     * This repeats the tab's own sort (DockerContainers.php): by position in userprefs.cfg, a container without one
     * counting as position 0, ties and a missing file keeping DockerClient's name order.
     * @param $names array container names in DockerClient order
     * @return array the same names in Docker tab order
     */
    public static function unraidOrder(array $names): array {
        $prefs = file_exists(ABSettings::$unraidUserPrefsFile) ? (array)@parse_ini_file(ABSettings::$unraidUserPrefsFile) : [];
        $prefs = array_map('strval', $prefs);
        $pos   = [];
        foreach (array_values($names) as $i => $name) {
            $index       = array_search((string)$name, $prefs, true);
            $pos[$name] = [$index === false ? 0 : (int)$index, $i];
        }
        $names = array_values($names);
        usort($names, fn($a, $b) => $pos[$a] <=> $pos[$b]);
        return $names;
    }

    /**
     * Sort docker containers, provided by dynamix DockerClient and provided order array
     * @param $containers array DockerClient container array
     * @param $order array order array; ignored when the Docker tab order applies ($mode, or else the saved setting, is 'unraid')
     * @param $reverse bool return the start order reversed (containers missing from $order come last when starting, first when stopping)
     * @param $mode string|null 'custom' or 'unraid' to sort as that mode would; null follows the saved setting
     * @return array with name as key and DockerClient info-array as value
     */
    public static function sortContainers($containers, $order, $reverse = false, $removeSkipped = true, array $group = [], ?string $mode = null) {
        global $abSettings;

        // Add isGroup default to false
        foreach ($containers as $key => $container) {
            $containers[$key]['isGroup'] = false;
        }

        $_containers = array_column($containers, null, 'Name');
        $useUnraid   = ($mode ?? $abSettings->containerOrderMode ?? '') === 'unraid';
        $unraid      = $useUnraid ? self::unraidOrder(array_keys($_containers)) : [];
        $memberGroup = [];
        if ($group) {
            $_containers = array_filter($_containers, function ($key) use ($group) {
                return in_array($key, $group);
            }, ARRAY_FILTER_USE_KEY);
        } else {
            $groups          = $abSettings->getContainerGroups();
            $appendinggroups = [];
            foreach ($groups as $groupName => $members) {
                $inRun = false;
                foreach ($members as $member) {
                    if (isset($_containers[$member])) {
                        $memberGroup[$member] = $groupName;
                        unset($_containers[$member]);
                        $inRun = true;
                    }
                }
                if (!$inRun) {
                    continue; // e.g. the extra schedule chose none of its containers
                }
                $appendinggroups['__grp__' . $groupName] = [
                    'isGroup' => true,
                    'Name'    => $groupName
                ];
            }
            $_containers = $_containers + $appendinggroups;
        }

        // A group sits where its first member is in the Docker tab order; a stack in the saved list too, which has no place for it
        $order = array_map(fn($name) => isset($memberGroup[$name]) && ($useUnraid || ABCompose::isStack($memberGroup[$name])) ? '__grp__' . $memberGroup[$name] : $name, $useUnraid ? $unraid : $order);
        $sortedContainers = [];
        foreach ($order as $name) {
            if (isset($_containers[$name])) {
                $sortedContainers[] = $_containers[$name];
                unset($_containers[$name]);
            }
        }
        $sortedContainers = array_merge($sortedContainers, $_containers);
        if ($removeSkipped) {
            // Every container, not only the ordered ones: one missing from the saved order is still skipped
            $sortedContainers = array_values(array_filter($sortedContainers, function ($container) use ($abSettings) {
                if ($container['isGroup'] || $abSettings->getContainerSpecificSettings($container['Name'])['skip'] != 'yes') {
                    return true;
                }
                self::backupLog("Not adding {$container['Name']} to sorted containers: should be ignored", self::LOGLEVEL_DEBUG);
                return false;
            }));
        }
        $sortedContainers = ABCompose::inOrder($sortedContainers, $memberGroup);
        return $reverse ? array_reverse($sortedContainers) : $sortedContainers;
    }


    /** Volumes and tar exclude options for a container, or null if its backup is skipped */
    public static function backupPlan($container) {
        global $abSettings;

        $containerSettings = $abSettings->getContainerSpecificSettings($container['Name']);

        if ($containerSettings['skipBackup'] == 'yes') {
            self::backupLog("Should NOT backup this container at all. Only include it in stop/start. Skipping backup...");
            return null;
        }

        self::backupLog(self::dump("Backup {$container['Name']} - Container Volumeinfo", [...($container['Volumes'] ?? []), ...ABMounts::of($container['Name'])]), self::LOGLEVEL_DEBUG);

        $volumes = self::getContainerVolumes($container);

        $external = array_filter($volumes, fn($volume) => !self::isVolumeWithinAppdata($volume));
        if ($external && $containerSettings['backupExtVolumes'] == 'no') {
            self::backupLog("Leaving out external volumes (Save external volumes? is No): " . implode(', ', $external));
            $volumes = array_diff_key($volumes, $external);
        } elseif ($external) {
            self::backupLog("Including external volumes (Save external volumes? is Yes): " . implode(', ', $external));
        }

        $tarExcludes = [
            '--exclude ' . escapeshellarg('/usr/local/share/docker/tailscale_container_hook'),
            '--exclude ' . escapeshellarg('.' . ABSnapshot::PREFIX . '*'), // a leftover btrfs snapshot can sit inside a volume, see ABSnapshot::btrfsFolder()
        ];
        // getContainerVolumes already dropped an excluded volume; tar needs its path only to cut it out of a volume around it.
        // Host folders only: a rootfs mapping ("/" trims to '') would contain every path, a named Docker volume none.
        $mapped = array_values(array_filter(array_map(fn($source) => rtrim($source, '/'), ABMounts::sources($container)), fn($path) => str_starts_with($path, '/')));
        if (!empty($containerSettings['exclude'])) {
            self::backupLog("Container got excludes! " . implode(", ", $containerSettings['exclude']), self::LOGLEVEL_DEBUG);
            foreach ($containerSettings['exclude'] as $exclude) {
                $exclude = rtrim($exclude, "/");
                if (!empty($exclude)) {
                    if (in_array($exclude, $mapped) && !self::isWithinVolumes($exclude, $volumes)) {
                        self::backupLog("Exclusion \"$exclude\" is a whole volume of this container, so that volume is left out");
                        continue;
                    }
                    // tar compares the text, so /mnt/user/... never matches a volume mapped as /mnt/cache/... (and the reverse).
                    // Checked against every mapped volume: one inside a volume this run leaves out (external, excluded) is moot, not wrong.
                    if (str_starts_with($exclude, '/') && strpbrk($exclude, '*?[') === false && !self::isWithinVolumes($exclude, $mapped)) {
                        self::backupLog("Exclusion \"$exclude\" is outside every volume of this container, so it excludes nothing. Its volumes: " . implode(', ', $mapped), self::LOGLEVEL_DEBUG);
                        self::noteForRun('exclusionOutside', $container['Name'], "\"$exclude\"", 'volumes: ' . implode(', ', $mapped));
                    }
                    $tarExcludes[] = '--exclude ' . escapeshellarg($exclude);
                }
            }
        }

        if (!empty($abSettings->globalExclusions)) {
            self::backupLog(self::dump('Global excludes', $abSettings->globalExclusions), self::LOGLEVEL_DEBUG);
            foreach ($abSettings->globalExclusions as $globalExclusion) {
                if (in_array($globalExclusion, $mapped) && !self::isWithinVolumes($globalExclusion, $volumes)) {
                    self::backupLog("Global exclusion \"$globalExclusion\" is a whole volume of this container, so that volume is left out", self::LOGLEVEL_DEBUG);
                    continue;
                }
                $tarExcludes[] = '--exclude ' . escapeshellarg($globalExclusion);
            }
        }

        return ['volumes' => array_values($volumes), 'tarExcludes' => $tarExcludes];
    }

    private static function isWithinVolumes($path, array $volumes) {
        return (bool)array_filter($volumes, fn($volume) => str_starts_with($path, rtrim($volume, '/') . '/'));
    }

    /** Keeps an item of a RUN_NOTES cause for reportRunNotes(); the same item noted again is listed once. $detail is shown after the name in the log */
    private static function noteForRun(string $cause, string $container, string $item, string $detail = '') {
        self::$runNotes[$cause][$container]['detail'] = $detail;
        self::$runNotes[$cause][$container]['items'][$item] = true;
    }

    /** Logs each noted cause as one warning with every item, and notifies it as one short line pointing to the log */
    public static function reportRunNotes() {
        foreach (self::$runNotes as $cause => $containers) {
            [$lead, $one, $many] = self::RUN_NOTES[$cause];
            $list  = [];
            $count = 0;
            foreach ($containers as $container => $note) {
                $list[] = $container . ($note['detail'] === '' ? '' : " ({$note['detail']})") . ': ' . implode(', ', array_keys($note['items']));
                $count += count($note['items']);
            }
            $names = array_keys($containers);
            $shown = self::firstOf($names, 3);
            sleep(1); // Unraid's notify drops a second notification of the same event within the same second
            self::backupLog("$lead ($count): " . implode('; ', $list), self::LOGLEVEL_WARN, true, false, "$count " . ($count === 1 ? $one : $many) . " ($shown) - see the backup log");
        }
        self::$runNotes = [];
    }

    /**
     * The heart func: take care of creating a backup!
     * @param $container array
     * @param $destination string The generated backup folder for this backup run
     * @param $plan array|null|false From backupPlan(); false works it out here
     * @return bool false when the backup failed or may lack a folder
     */
    public static function backupContainer($container, $destination, $plan = false) {
        global $abSettings, $dockerClient;

        if ($plan === false) {
            $plan = self::backupPlan($container);
        }
        if ($plan === null) {
            return true;
        }
        $volumes           = $plan['volumes'];
        $tarExcludes       = $plan['tarExcludes'];
        $containerSettings = $abSettings->getContainerSpecificSettings($container['Name']);
        $whole             = !in_array($container['Name'], ABMounts::$unread, true); // false: the archive is still made, but it may lack a folder

        if (empty($volumes)) {
            if (!$whole) {
                return false; // ABMounts logged why
            }
            self::backupLog($container['Name'] . " does not have any volume to back up! Skipping. Please consider ignoring this container.", self::LOGLEVEL_WARN);
            return true;
        }

        $destination = $destination . "/" . $container['Name'] . '.tar';

        // -P: tar -c stored absolute names; without it --diff reads them from the cwd, /usr/local/emhttp on Unraid (local_prepend.php)
        $tarVerifyOptions = array_merge($tarExcludes, ['--diff', '-P']); // Add excludes to the beginning - https://unix.stackexchange.com/a/33334
        $tarOptions       = array_merge($tarExcludes, ['-c', '-P']);    // Add excludes to the beginning - https://unix.stackexchange.com/a/33334

        if ($abSettings->ignoreExclusionCase == 'yes') {
            $tarOptions[]       = '--ignore-case';
            $tarVerifyOptions[] = '--ignore-case';
        }

        switch ($abSettings->compression) {
            case 'yes':
                $tarOptions[] = '-z'; // GZip
                $destination  .= '.gz';
                break;
            case 'yesMulticore':
                $cpuCount     = $abSettings->compressionCpuLimit;
                $tarOptions[] = '-I "zstd -T' . $cpuCount . '"'; // zst multicore
                $destination  .= '.zst';
                break;
        }
        self::backupLog("Target archive: " . $destination, self::LOGLEVEL_DEBUG);

        $tarOptions[] = $tarVerifyOptions[] = '-f ' . escapeshellarg($destination); // Destination file

        foreach ($volumes as $volume) {
            $tarOptions[] = $tarVerifyOptions[] = escapeshellarg($volume);
        }
        $finalTarOptions       = implode(" ", $tarOptions);
        $finalTarVerifyOptions = implode(" ", $tarVerifyOptions);

        self::backupLog("Generated tar command: " . $finalTarOptions, self::LOGLEVEL_DEBUG);
        self::backupLog("Backing up " . $container['Name'] . ': ' . implode(', ', $volumes) . '...');

        $tarBackupTimer = time();

        $output = $resultcode = null;
        exec(ABSnapshot::command("tar " . $finalTarOptions, $volumes) . " 2>&1 " . ABSettings::$externalCmdPidCapture, $output, $resultcode);
        self::backupLog("Tar out: " . implode('; ', $output), self::LOGLEVEL_DEBUG);
        ABIntegrity::wrote($destination);

        if (ABSnapshot::setupFailed($resultcode, $output)) {
            return false;
        }
        $made              = is_file($destination) && filesize($destination) > 0; // a full destination can leave none, or an empty one
        self::$archiveMade = self::$archiveMade || $made;
        if ($resultcode > 0 && self::abortRequested()) {
            self::backupLog("The abort stopped tar.");
            return false;
        }
        if ($resultcode > 0) {
            $ignored = $made && $containerSettings['ignoreBackupErrors'] == 'yes';
            self::backupLog("tar creation failed! Tar said: " . implode('; ', $output), $ignored ? self::LOGLEVEL_INFO : self::LOGLEVEL_ERR);

            if (($hint = ABVerify::changedWhileRead($output, empty(self::$leftRunning[$container['Name']]))) !== '') {
                self::backupLog($hint); // info, not error: the failure line already sent the notification
            }

            // Debug log: what still holds files open in the volumes
            foreach ($volumes as $volume) {
                $output = null;
                exec("lsof -nl +D " . escapeshellarg($volume), $output);
                self::backupLog(self::dump("lsof($volume)", $output), self::LOGLEVEL_DEBUG);
            }

            ABIntegrity::$unverified[] = basename($destination); // kept despite the failure, so it gets no checksum
            return $whole && $ignored;
        }

        $size    = filesize($destination);
        $created = 'Archive created (' . ($size === false ? '' : self::bytes($size) . ', ') . 'took ' . self::took(time() - $tarBackupTimer) . ')';

        if (self::abortRequested()) {
            self::backupLog($created);
            return $whole;
        }

        if ($containerSettings['verifyBackup'] == 'yes') {
            $tarVerifyTimer = time();
            self::backupLog("$created, verifying...");
            self::backupLog("Final verify command: " . $finalTarVerifyOptions, self::LOGLEVEL_DEBUG);

            $output = $resultcode = null;
            exec(ABSnapshot::command("tar " . $finalTarVerifyOptions, $volumes) . " 2>&1 " . ABSettings::$externalCmdPidCapture, $output, $resultcode);
            self::backupLog("Tar out: " . implode('; ', $output), self::LOGLEVEL_DEBUG);

            if (ABSnapshot::setupFailed($resultcode, $output)) {
                return false;
            }
            if ($resultcode > 0 && self::abortRequested()) {
                self::backupLog("The abort stopped the verification.");
                return false;
            }
            if ($resultcode > 0) {
                self::backupLog("tar verification failed! Tar said: " . implode('; ', $output), $containerSettings['ignoreBackupErrors'] == 'yes' ? self::LOGLEVEL_INFO : self::LOGLEVEL_ERR);
                ABVerify::explain($output, empty(self::$leftRunning[$container['Name']]));

                // Debug log: what still holds files open in the volumes, and the container's state now
                foreach ($volumes as $volume) {
                    $output = null;
                    exec("lsof -nl +D " . escapeshellarg($volume), $output);
                    self::backupLog(self::dump("lsof($volume)", $output), self::LOGLEVEL_DEBUG);
                }

                $nowRunning = $dockerClient->getDockerContainers();
                foreach ($nowRunning as $nowRunningContainer) {
                    if ($nowRunningContainer["Name"] == $container['Name']) {
                        self::backupLog(self::dump('AFTER verify', $nowRunningContainer), self::LOGLEVEL_DEBUG);
                    }
                }
                ABIntegrity::$unverified[] = basename($destination); // kept despite the failure, so it gets no checksum
                return $whole && $containerSettings['ignoreBackupErrors'] == 'yes';
            } else {
                self::backupLog("Verified (took " . self::took(time() - $tarVerifyTimer) . ")");
            }
        } else {
            self::backupLog($created);
            self::backupLog("Skipping verification for this container because it's not wanted!", self::LOGLEVEL_WARN);
            ABIntegrity::$unverified[] = basename($destination);
        }
        return $whole;
    }

    /**
     * Writes the flash drive backup zip into $destination
     * @param $destination string
     * @param $script string Unraid's flash_backup script
     * @return bool
     */
    public static function backupFlash($destination, $script = '/usr/local/emhttp/webGui/scripts/flash_backup') {
        global $abSettings;

        if (!file_exists($script)) {
            self::backupLog("The flash backup script is not available!", self::LOGLEVEL_ERR);
            return false;
        }

        $docroot = '/usr/local/emhttp';
        $vars    = parse_ini_file(ABSettings::$emhttpVars) ?: [];
        $server  = str_replace(' ', '_', strtolower($vars['NAME'] ?? 'tower'));
        $name    = "$server-v" . ($vars['version'] ?? 'unknown') . "-boot-backup-" . date('Ymd-Hi') . ".zip";
        $target  = $destination . '/' . $name;

        // Unraid 7.4+ streams the zip to stdout; older releases write it elsewhere and print its file name.
        // stdout is the zip, so errors go to a file of their own, opened first so the shell's error about $target lands there too
        $errFile = tempnam(ABSettings::$tempFolder, 'flash_backup_err_');
        $output  = $resultcode = null;
        exec(escapeshellarg($script) . ($errFile ? ' 2> ' . escapeshellarg($errFile) : '') . ' > ' . escapeshellarg($target) . ' ' . ABSettings::$externalCmdPidCapture, $output, $resultcode);
        $scriptSaid = $errFile ? trim((string)@file_get_contents($errFile, false, null, 0, 4096)) : '';
        $scriptSaid = $scriptSaid === '' ? '' : " Error output: " . str_replace("\n", '; ', $scriptSaid);
        if ($errFile) {
            @unlink($errFile);
        }

        if (!is_file($target)) {
            self::backupLog("Flash backup failed: cannot write to $destination!" . $scriptSaid, self::LOGLEVEL_ERR);
            return false;
        }

        $isZip = file_get_contents($target, false, null, 0, 4) === "PK\x03\x04";
        if ($resultcode != 0 && ($isZip || filesize($target) === 0)) { // a full destination can leave no byte of the zip
            $why = ABCause::flash($resultcode, $destination);
            @unlink($target);
            if (self::abortRequested()) {
                self::backupLog("The abort stopped the flash backup.");
            } else {
                self::backupLog("Flash backup failed: $why" . $scriptSaid, self::LOGLEVEL_ERR);
            }
            return false;
        }
        if (!$isZip) {
            // The file name is the last line; read only the start in case the script printed something large.
            $lines   = preg_split('/\R/', trim((string)file_get_contents($target, false, null, 0, 4096)));
            $printed = trim(end($lines));
            unlink($target);
            self::backupLog("flash backup returned: " . $printed, self::LOGLEVEL_DEBUG);
            if ($printed === '') {
                self::backupLog("Flash backup failed: the flash backup script wrote nothing to $destination (" . ABCause::room($destination) . ")!" . $scriptSaid, self::LOGLEVEL_ERR);
                return false;
            }
            if (!preg_match('/\A[A-Za-z0-9_.-]+-(flash|boot)-backup-[0-9-]+\.zip\z/', $printed)) {
                self::backupLog("Flash backup failed: unexpected answer from script! See debug log." . $scriptSaid, self::LOGLEVEL_ERR);
                return false;
            }

            $why = ABCause::copy($docroot . '/' . $printed, $destination . '/' . $printed);
            // Following is from Download.php
            if (($backup = readlink($docroot . '/' . $printed)) && basename($backup) === $printed) {
                unlink($backup);
            }
            @unlink($docroot . '/' . $printed);
            if ($why !== null) {
                self::backupLog("Copying the flash backup to $destination failed: $why", self::LOGLEVEL_ERR);
                return false;
            }
            $target = $destination . '/' . $printed;
        }

        // unzip reads every entry, so a damaged zip fails the run now instead of at restore time
        $output = $resultcode = null;
        exec('unzip -tq ' . escapeshellarg($target) . ' 2>&1 ' . ABSettings::$externalCmdPidCapture, $output, $resultcode);
        if (self::abortRequested()) {
            return false;
        }
        if ($resultcode == 127) {
            self::backupLog("unzip is not available, so the flash backup was not tested.", self::LOGLEVEL_WARN);
        } elseif ($resultcode > 1) {
            self::backupLog("Flash backup failed: the zip is damaged! unzip said: " . implode('; ', $output), self::LOGLEVEL_ERR);
            return false;
        }

        ABIntegrity::wrote($target);
        self::backupLog("Flash backup created!");
        if (!empty($abSettings->flashBackupCopy)) {
            self::copyFlash($target, $abSettings->flashBackupCopy);
        }
        return true;
    }

    /** Copies the flash zip $target to the second folder $folder (flashBackupCopy) */
    private static function copyFlash(string $target, string $folder): void {
        self::backupLog("Copying the flash backup to '$folder' as well...");
        ABCause::warnIfMemory($folder);
        if (($why = ABCause::copy($target, $folder . '/' . basename($target))) !== null) {
            self::backupLog("Copying the flash backup to '$folder' FAILED: $why", self::LOGLEVEL_ERR);
        }
    }

    /** Starts a run: takes the run lock, clears the last run's logs, abort request and command PID, records this process; false, with a notification, when the lock file cannot be opened or another backup, restore or check holds the lock ($wait: for up to 12 hours) */
    public static function claimRun($wait = false) {
        $lockFile = ABSettings::$tempFolder . '/' . ABSettings::$stateFileLock;
        $lock     = @fopen($lockFile, 'ce'); // 'e': commands this run starts must not inherit the lock
        if ($lock === false) {
            self::notify("[AppdataBackup] Error!", "Cannot start", "Could not open the run lock '$lockFile'.", 'alert');
            return false;
        }
        $giveUp = time() + 12 * 3600;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (!$wait || time() >= $giveUp) {
                self::notify("Appdata Backup", "Still running", "There is something running already.");
                return false;
            }
            sleep(30);
        }
        self::$runLock = $lock;
        register_shutdown_function([self::class, 'reportCrash']);
        if (file_exists(ABSettings::$tempFolder . '/' . ABSettings::$stateFileAbort)) {
            unlink(ABSettings::$tempFolder . '/' . ABSettings::$stateFileAbort);
        }
        @unlink(ABSettings::$tempFolder . '/' . ABSettings::$stateExtCmd); // left by an older version, or by a command shell that was killed
        exec("rm -f " . escapeshellarg(ABSettings::$tempFolder) . "/*.log");
        file_put_contents(ABSettings::$tempFolder . '/' . ABSettings::$stateFileScriptRunning, getmypid());
        return true;
    }

    /**
     * Checks, if backup/restore is running
     * @param $externalCmd bool Check external commands (tar or something else) which was started by backup/restore?
     * @return array|false|string|string[]|null
     */
    public static function scriptRunning($externalCmd = false) {
        $filePath = ABSettings::$tempFolder . '/' . ($externalCmd ? ABSettings::$stateExtCmd : ABSettings::$stateFileScriptRunning);
        $pid      = file_exists($filePath) ? file_get_contents($filePath) : false;
        if (!$pid) {
            // lockfile not there: process not running anymore
            return false;
        }
        $pid = preg_replace("/\D/", '', $pid); // Filter any non digit characters.
        if (file_exists('/proc/' . $pid)) {
            return $pid;
        } else {
            unlink($filePath); // Remove dead state file
            return false;
        }
    }

    /** What the job holding the lock is doing, from its script name, for the buttons it blocks */
    public static function runningJob($pid) {
        $args   = explode("\0", (string)@file_get_contents("/proc/$pid/cmdline"));
        $script = current(array_filter($args, fn($arg) => str_ends_with($arg, '.php')));
        if (basename((string)$script) === 'backup.php' && in_array('extra', $args, true)) {
            return 'Extra schedule backup in progress';
        }
        return ['backup.php' => 'Backup in progress', 'restore.php' => 'Restore in progress', 'verify.php' => 'Checksum check in progress'][basename((string)$script)] ?? 'Another job is running';
    }

    /**
     * @return bool
     */
    public static function abortRequested() {
        return file_exists(ABSettings::$tempFolder . '/' . ABSettings::$stateFileAbort);
    }

    /**
     * Helper, to get all host paths of a container
     * @param $container
     * @return array
     */
    public static function getContainerVolumes($container, $skipExclusionCheck = false) {
        global $abSettings;

        $volumes  = [];
        $excluded = [];
        foreach (ABMounts::sources($container) as $source) {
            $hostPath = rtrim($source, '/');
            if (empty($hostPath)) {
                self::backupLog("This volume is empty (rootfs mapped??)! Ignoring.", self::LOGLEVEL_DEBUG);
                continue;
            }

            if (!$skipExclusionCheck) {
                $containerSettings = $abSettings->getContainerSpecificSettings($container['Name']);

                if (in_array($hostPath, $containerSettings['exclude'])) {
                    self::backupLog("Ignoring '$hostPath' because it's listed in the container's exclusions list!", self::LOGLEVEL_DEBUG);
                    $excluded[] = $hostPath;
                    continue;
                }

                if (in_array($hostPath, $abSettings->globalExclusions)) {
                    self::backupLog("Ignoring '$hostPath' because it's listed in the global exclusions list!", self::LOGLEVEL_DEBUG);
                    $excluded[] = $hostPath;
                    continue;
                }
            }

            if (!str_starts_with($hostPath, '/')) {
                self::backupLog("'$hostPath' is a Docker volume, not a folder on the host, so it is not backed up.", self::LOGLEVEL_DEBUG);
                self::noteForRun('dockerVolume', $container['Name'], "\"$hostPath\"");
                continue;
            }

            if (!file_exists($hostPath)) {
                self::backupLog("'$hostPath' does NOT exist! Please check your mappings! Skipping it for now.", self::LOGLEVEL_ERR);
                continue;
            }
            if (in_array($hostPath, $abSettings->allowedSources)) {
                self::backupLog("Removing container mapping \"$hostPath\" because it is a source path (exact match)!");
                continue;
            }
            $volumes[] = $hostPath;
        }

        // Excluded volumes join the nesting check, so volumes inside them go too: the settings page lists only the outer one
        $volumes = array_unique(array_merge($volumes, $excluded)); // Remove duplicate Array values => https://forums.unraid.net/topic/137710-plugin-appdatabackup/?do=findComment&comment=1256267

        usort($volumes, function ($a, $b) {
            return strlen($a) <=> strlen($b);
        });
        self::backupLog(self::dump('sorted volumes', $volumes), self::LOGLEVEL_DEBUG);

        /**
         * Check volumes against nesting
         * Maybe someone has a better idea how to solve it efficiently?
         */
        foreach ($volumes as $volume) {
            foreach ($volumes as $key2 => $volume2) {
                if ($volume !== $volume2 && self::isVolumeWithinAppdata($volume) && str_starts_with($volume2, $volume . '/')) { // Trailing slash assures whole directory name => https://forums.unraid.net/topic/136995-pluginbeta-appdatabackup/?do=findComment&comment=1255260
                    self::backupLog("'$volume2' is within mapped volume '$volume'! Ignoring!");
                    unset($volumes[$key2]);
                }
            }
        }
        return array_diff($volumes, $excluded);
    }

    /**
     * Is a given volume internal or external mapping?
     * @param $volume
     * @return bool
     */
    public static function isVolumeWithinAppdata($volume) {
        global $abSettings;
        static $logged = []; // the nesting check calls this for every pair of volumes

        foreach ($abSettings->allowedSources as $appdataPath) {
            if (str_starts_with($volume, $appdataPath . '/')) { // Add trailing slash to get exact match! Assures whole dir name!
                if (!isset($logged[$volume])) {
                    self::backupLog("Volume '$volume' IS within AppdataPath '$appdataPath'!", self::LOGLEVEL_DEBUG);
                    $logged[$volume] = true;
                }
                return true;
            }
        }
        return false;
    }

    /** The first $max of $names, then "and N more" for the rest */
    public static function firstOf(array $names, int $max): string {
        return implode(', ', array_slice($names, 0, $max)) . (count($names) > $max ? ' and ' . (count($names) - $max) . ' more' : '');
    }

    /** $seconds as "3 s", "4 min 12 s" or "1 h 2 min" */
    public static function took($seconds) {
        if ($seconds < 60) {
            return "$seconds s";
        }
        return $seconds < 3600 ? intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s' : intdiv($seconds, 3600) . ' h ' . intdiv($seconds % 3600, 60) . ' min';
    }

    public static function bytes($bytes) {
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $unit) {
            // 1000s, as Unraid's own pages count
            if ($bytes < 1000 || $unit === 'TB') {
                return round($bytes, $unit === 'B' ? 0 : 1) . ' ' . $unit;
            }
            $bytes /= 1000;
        }
    }

    /** "$label:" then $value one field per line, nested values indented below: print_r's layout without its brackets */
    public static function dump($label, $value) {
        return $label . ':' . self::dumpValue($value, '  ');
    }

    private static function dumpValue($value, $indent) {
        if (!is_array($value) || $value === []) {
            return ' ' . match (true) {
                $value === true => 'yes',
                $value === false => 'no',
                $value === null, $value === '', $value === [] => '-',
                default => (string)$value,
            };
        }
        $lines = '';
        foreach ($value as $key => $item) {
            $lines .= PHP_EOL . $indent . (array_is_list($value) ? '-' : "$key:") . self::dumpValue($item, $indent . '  ');
        }
        return $lines;
    }

    /** $path with glob()'s metacharacters escaped, so a [, ? or * in a folder name matches only itself */
    public static function globQuote($path) {
        return addcslashes($path, '\\*?[');
    }

    /** Flushes these files and folders to disk, one by one (sync -f does not reach the disks through /mnt/user), as a command Abort can kill. null, or what sync said (its exit code if nothing) when it failed */
    public static function flush(array $paths): ?string {
        $output = $resultcode = null;
        exec('sync ' . implode(' ', array_map('escapeshellarg', $paths)) . ' 2>&1 ' . ABSettings::$externalCmdPidCapture, $output, $resultcode);
        return $resultcode === 0 ? null : (implode('; ', $output) ?: "exit $resultcode");
    }

    public static function errorHandler(int $errno, string $errstr, string $errfile, int $errline, array $errcontext = []): bool {
        // @ leaves only fatal levels in error_reporting(). Unraid's php.ini leaves out E_WARNING, so never test $errno against it.
        if ((error_reporting() & ~self::FATAL_ERRORS) === 0) {
            return false;
        }
        $errStr = "got PHP error: $errno / $errstr $errfile:$errline with context: " . json_encode($errcontext);
        file_put_contents("/tmp/appdata.backup_phperr", $errStr . PHP_EOL, FILE_APPEND);
        self::backupLog("PHP-ERROR occurred! $errno / $errstr $errfile:$errline", self::LOGLEVEL_DEBUG);

        return true;
    }

    /** Shutdown function from claimRun(): a fatal error skips the scripts' own ending, so the run reports it here */
    public static function reportCrash() {
        $error = error_get_last();
        if (!$error || !($error['type'] & self::FATAL_ERRORS)) {
            return; // error_get_last() also holds a warning left by @
        }
        $stopped = self::$stoppedByRun ? ' Still stopped by this run: ' . implode(', ', array_keys(self::$stoppedByRun)) . '.' : '';
        self::backupLog("The run crashed with a PHP error: " . strtok($error['message'], "\n") . '.' . $stopped, self::LOGLEVEL_ERR);
        self::backupLog(self::dump('PHP error', $error), self::LOGLEVEL_DEBUG);
    }

    /** Starts containers and group members in start order; false if an abort was requested */
    private static function startContainers($containers) {
        self::backupLog("Set containers to previous state");
        foreach ($containers as $_container) {
            $resolvedContainer = self::resolveContainer($_container);
            foreach (($resolvedContainer !== false ? $resolvedContainer : [$_container]) as $container) {
                self::setCurrentContainerName($container);
                ABSteps::detail($container['Name']);
                self::startContainer($container);

                if (self::abortRequested()) {
                    return false;
                }
            }
            self::setCurrentContainerName($_container, true);
        }

        self::setCurrentContainerName(null);
        return true;
    }

    /** Ends an aborted run: starts every container it stopped and did not start again, in start order (any missing from it last); the abort request cannot cut this short */
    public static function startAfterAbort() {
        global $sortedStartContainers;

        $toStart = [];
        foreach ($sortedStartContainers ?? [] as $_container) {
            $resolvedContainer = self::resolveContainer($_container);
            foreach (($resolvedContainer !== false ? $resolvedContainer : [$_container]) as $container) {
                if (isset(self::$stoppedByRun[$container['Name']])) {
                    $toStart[$container['Name']] = $container;
                }
            }
        }
        foreach (array_diff_key(self::$stoppedByRun, $toStart) as $name => $_) {
            $toStart[$name] = ['Name' => $name, 'isGroup' => false]; // not in the start list: started last rather than left down
        }
        self::setCurrentContainerName(null);

        if (!$toStart) {
            self::backupLog("Backup cancelled! No container is left stopped by this run.", self::LOGLEVEL_WARN);
            return;
        }
        self::backupLog("Backup cancelled! Starting the containers this run stopped: " . implode(', ', array_keys($toStart)), self::LOGLEVEL_WARN);
        ABNetDeps::forgetFailures();
        foreach ($toStart as $container) {
            self::setCurrentContainerName($container);
            ABSteps::detail($container['Name']);
            self::startContainer($container);
        }
        self::setCurrentContainerName(null);
    }

    public static function doBackupMethod($method, $containerListOverride = null) {
        global $abSettings, $dockerContainers, $sortedStopContainers, $sortedStartContainers, $abDestination;

        self::backupLog(__METHOD__ . ': $containerListOverride: ' . implode(', ', array_column(($containerListOverride ?? []), 'Name')), self::LOGLEVEL_DEBUG);

        switch ($method) {
            case 'stopAll':

                $backupOrder = $containerListOverride ? array_reverse($containerListOverride) : $sortedStopContainers;
                $startOrder  = $containerListOverride ?: $sortedStartContainers;
                $plans       = [];
                $started     = false;
                $skipped     = [];
                $top         = $containerListOverride === null; // a group in one-after-the-other runs this case nested, without steps
                $queued      = 0;

                self::backupLog("Method: Stop all containers before continuing.");
                if ($top) {
                    ABSteps::start('Stopping containers');
                }
                foreach ($backupOrder as $_container) {
                    $resolvedContainer = self::resolveContainer($_container, true);
                    foreach (($resolvedContainer !== false ? $resolvedContainer : [$_container]) as $container) {
                        if (self::abortRequested()) { // before each stop: a skipped or failed stop below continues without a check
                            return false;
                        }
                        self::setCurrentContainerName($container);
                        ABSteps::detail($container['Name']);
                        $preContainerRet = ABHelper::handlePrePostScript($abSettings->preContainerBackupScript, 'pre-container', $container['Name']);
                        if ($preContainerRet === 2) {
                            self::backupLog("preContainer script decided to skip backup.");
                            $skipped[]                   = $container['Name'];
                            self::$skipStartContainers[] = $container['Name']; // never stopped, so not started either
                            self::setCurrentContainerName($container, true);
                            continue;
                        }
                        if (self::abortRequested()) { // Abort clicked while the pre-container script ran
                            return false;
                        }
                        if (!self::stopContainer($container)) {
                            $skipped[] = $container['Name'];
                            self::setCurrentContainerName($container, true);
                            continue;
                        }
                        $queued++;
                        if ($abSettings->snapshotMode == 'yes') {
                            $plans[$container['Name']] = self::backupPlan($container);
                        }
                    }
                    self::setCurrentContainerName($_container, true);
                }

                self::setCurrentContainerName(null);

                if (self::abortRequested()) {
                    return false;
                }

                if ($plans) {
                    $volumes = array_merge(...array_column(array_filter($plans), 'volumes'));
                    if ($volumes && ABSnapshot::create($volumes)) {
                        self::backupLog("Snapshots taken - starting the containers before the backup.");
                        if ($top) {
                            ABSteps::start('Starting containers');
                        }
                        if (!self::startContainers($startOrder)) {
                            return false;
                        }
                        $started = true;
                    } elseif ($volumes) {
                        self::backupLog("Snapshots are not possible for this run - backing up with the containers stopped.", self::LOGLEVEL_WARN);
                    }
                }

                if ($top) {
                    if (!$started) {
                        ABSteps::startContainersLast();
                    }
                    ABSteps::start('Backing up containers');
                } else {
                    self::backupLog("Starting backup for containers");
                }
                $done = 0;
                foreach ($backupOrder as $_container) {
                    $resolvedContainer = self::resolveContainer($_container, true);
                    foreach (($resolvedContainer !== false ? $resolvedContainer : [$_container]) as $container) {
                        self::setCurrentContainerName($container);
                        if (in_array($container['Name'], $skipped)) {
                            self::setCurrentContainerName($container, true);
                            continue;
                        }
                        ABSteps::detail($container['Name'] . ', ' . ++$done . ' of ' . $queued);

                        $backedUp = self::backupContainer($container, $abDestination, array_key_exists($container['Name'], $plans) ? $plans[$container['Name']] : false);
                        if (!$backedUp) {
                            self::$errorOccured = true;
                        }

                        ABHelper::handlePrePostScript($abSettings->postContainerBackupScript, 'post-container', $container['Name']);

                        if (self::abortRequested()) {
                            return false;
                        }

                        ABUpdate::afterBackup($container['Name'], $backedUp);

                        if (self::abortRequested()) {
                            return false;
                        }
                    }
                    self::setCurrentContainerName($_container, true);
                }

                self::setCurrentContainerName(null);
                ABSnapshot::destroyAll();

                if (self::abortRequested()) {
                    return false;
                }

                if ($top) { // a group's run is not the end of the backup
                    self::handlePrePostScript($abSettings->postBackupScript, 'post-backup', $abDestination);
                }

                if (self::abortRequested()) {
                    return false;
                }

                if (!$started) {
                    if ($top) {
                        ABSteps::start('Starting containers');
                    }
                    if (!self::startContainers($startOrder)) {
                        return false;
                    }
                }

                break;
            case 'oneAfterTheOther':
                self::backupLog("Method: Stop/Backup/Start");
                if ($containerListOverride === null) {
                    ABSteps::start('Backing up containers');
                }

                $list = $containerListOverride ?: $sortedStopContainers;
                $done = 0;
                foreach ($list as $container) {
                    if (self::abortRequested()) { // before each container: a skipped or failed stop below continues without a check
                        return false;
                    }
                    ABSteps::detail($container['Name'] . ', ' . ++$done . ' of ' . count($list));

                    if ($container['isGroup']) {
                        $groupContainers = self::resolveContainer($container);
                        if (!empty($groupContainers)) {
                            if (!self::doBackupMethod('stopAll', $groupContainers)) {
                                return false;
                            }
                            self::setCurrentContainerName($container, true);
                        }
                        continue;
                    }

                    self::setCurrentContainerName($container);
                    $preContainerRet = ABHelper::handlePrePostScript($abSettings->preContainerBackupScript, 'pre-container', $container['Name']);
                    if ($preContainerRet === 2) {
                        self::backupLog("preContainer script decided to skip backup.");
                        self::setCurrentContainerName($container, true);
                        continue;
                    }
                    if (self::abortRequested()) { // Abort clicked while the pre-container script ran
                        return false;
                    }

                    if (!self::stopContainer($container)) {
                        self::startContainer($container); // starts only one whose state was unreadable after the stop; stopContainer() marked the rest
                        self::setCurrentContainerName($container, true);
                        continue;
                    }

                    if (self::abortRequested()) {
                        return false;
                    }

                    $plan     = self::backupPlan($container);
                    $snapshot = $abSettings->snapshotMode == 'yes' && !empty($plan['volumes']) && ABSnapshot::create($plan['volumes']);
                    if ($snapshot) {
                        self::backupLog("Snapshot taken - starting the container before the backup.");
                        self::startContainer($container);
                    }

                    $backedUp = self::backupContainer($container, $abDestination, $plan);
                    if (!$backedUp) {
                        self::$errorOccured = true;
                    }

                    ABHelper::handlePrePostScript($abSettings->postContainerBackupScript, 'post-container', $container['Name']);
                    ABSnapshot::destroyAll();

                    if (self::abortRequested()) {
                        return false;
                    }

                    ABUpdate::afterBackup($container['Name'], $backedUp);

                    if (self::abortRequested()) {
                        return false;
                    }

                    if (!$snapshot) {
                        self::startContainer($container);
                    }

                    if (self::abortRequested()) {
                        return false;
                    }
                    self::setCurrentContainerName($container, true);
                }
                self::handlePrePostScript($abSettings->postBackupScript, 'post-backup', $abDestination);

                break;
        }
        return true;
    }

    /**
     * resolves a container group. Special note goes to the param $reverse: We MUST reverse if the input order is NOT start-order oriented!
     * @param $container
     * @param $reverse
     * @return array|false
     */
    public static function resolveContainer($container, $reverse = false) {
        if ($container['isGroup']) {
            self::setCurrentContainerName($container);
            self::backupLog("Reached a group: " . $container['Name'], self::LOGLEVEL_DEBUG);
            $sortedGroupContainers = self::groupMembers($container['Name'], $reverse);
            self::backupLog("Containers in this group: " . implode(', ', array_column($sortedGroupContainers, 'Name')), self::LOGLEVEL_DEBUG);
            return $sortedGroupContainers;
        }
        return false;
    }

    /** $group's members in the run's containers ($dockerContainers), in the group's start order, a stack's from the saved list ($reverse: reversed); with $removeSkipped, not the Skip? Yes ones. Only for a group sortContainers listed: a name that is no group gets every container, or none */
    public static function groupMembers(string $group, bool $reverse = false, bool $removeSkipped = true): array {
        global $dockerContainers, $abSettings;
        $order = ABCompose::isStack($group) ? $abSettings->containerOrder : $abSettings->containerGroupOrder[$group] ?? [];
        return self::sortContainers($dockerContainers ?: [], $order, $reverse, $removeSkipped, $abSettings->getContainerGroups($group));
    }

    public static function setCurrentContainerName($container, $remove = false) {
        if (empty($container)) {
            self::$currentContainerName = [];
            return;
        }

        if (empty(self::$currentContainerName) && !$remove) {
            self::$currentContainerName = $container['isGroup'] ? [$container['Name'], ''] : [$container['Name']];
            return;
        }

        if ($remove) {
            if (count(self::$currentContainerName) > 1) {
                $lastKey = array_key_last(self::$currentContainerName);
                if ($container['isGroup']) {
                    unset(self::$currentContainerName[$lastKey - 1]);
                } else {
                    self::$currentContainerName[$lastKey] = '';
                }

            } else {
                self::$currentContainerName = [];
            }

        } else {
            if ($container['isGroup']) {
                $lastElem                     = array_pop(self::$currentContainerName);
                self::$currentContainerName[] = $container['Name'];
                self::$currentContainerName[] = $lastElem;
            } else {
                $lastKey                              = array_key_last(self::$currentContainerName);
                self::$currentContainerName[$lastKey] = $container['Name'];
            }
        }

        self::$currentContainerName = array_values(self::$currentContainerName);
    }
}
