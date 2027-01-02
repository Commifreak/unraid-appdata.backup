<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABHelper.php';

/** Which containers a run handles: Docker's list once the pre-run script is done, without the ones it must not stop (see leftAlone()) */
class ABRunList {

    /** Tries to read Docker's containers, and the seconds between them */
    private const TRIES = 3, WAIT = 5;

    /** Name => container from before the pre-run script; null without a script, or when Docker could not be read then */
    private static ?array $before = null;
    /** Names of the containers that ended during that script as they should: no warning calls them missing or renamed */
    private static array $ended = [];
    /** Names of the containers Docker lists but that could not be read */
    private static array $unread = [];

    /** Call before the pre-run script */
    public static function remember(ABSettings $settings): void {
        if ($settings->preRunScript !== '' && !$settings->flashOnly()) {
            self::$before = self::now();
            foreach (self::$unread as $name) {
                self::$before[$name] = ['Name' => $name, 'Temporary' => null]; // it was there, so the script did not make it
            }
        }
    }

    /** Docker's containers now, each with 'Temporary' (see byName()); null when they could not be read, which fails the run. Logs the ones that ended during the pre-run script, going by $loaded's settings for $schedule */
    public static function read(ABSettings $loaded, string $schedule): ?array {
        $now = self::now();
        if ($now === null) {
            if (!self::$before && !ABHelper::isDockerRunning()) {
                return []; // Docker is stopped, and none was seen before the script: see noneBackedUp()
            }
            self::fail("Docker's containers could not be read, so none of them is backed up!");
            return null;
        }
        if ($gone = array_diff_key(self::$before ?? [], $now, array_flip(self::$unread))) {
            self::logGone(self::settings($loaded, $schedule, $gone), $gone); // loading the settings may have dropped their rows: its one read of Docker's list can fail
        }
        return array_values($now);
    }

    /** $gone: from before the pre-run script. One this run should back up fails the run, so retention does not count the set as a good one; a temporary one does not */
    private static function logGone(ABSettings $settings, array $gone): void {
        $lost = $temporary = [];
        foreach ($settings->scheduleContainers(array_values($gone)) as $ct) {
            $wanted = self::wanted($settings, $ct['Name']);
            if ($wanted && !$ct['Temporary']) {
                $lost[] = $ct['Name'];
                continue;
            }
            self::$ended[] = $ct['Name'];
            if ($wanted) {
                $temporary[] = $ct['Name'];
            }
        }
        if ($temporary) {
            ABHelper::backupLog('Temporary containers (docker run --rm) that ended during the pre-run script, so they are not backed up: ' . implode(', ', $temporary));
        }
        if ($lost) {
            self::fail('These containers were there before the pre-run script and are gone after it, so they are not backed up: ' . implode(', ', $lost)
                . '. If the script is meant to remove them, set their Skip? to Yes on the ' . self::tab($settings) . '.');
        }
    }

    /** $loaded's settings for $schedule, matched to $containers, not to the ones listed on loading: the pre-run script may have made one with saved settings */
    public static function settings(ABSettings $loaded, string $schedule, ?array $containers): ABSettings {
        return $loaded->keepListed([...array_column($containers ?? [], 'Name'), ...self::$unread], self::$ended)->forSchedule($schedule);
    }

    /** The ones of read()'s $containers this run handles; logs the ones it leaves alone, and fails for one that could not be read */
    public static function handled(ABSettings $settings, ?array $containers): array {
        $handled = $left = [];
        foreach ($settings->scheduleContainers($containers ?? []) as $ct) {
            $why = self::leftAlone($settings, $ct);
            if ($why === null) {
                $handled[] = $ct;
            } elseif (!self::skipped($settings, $ct['Name'])) {
                $left[$why][] = $ct['Name'];
            }
        }
        $temporary = 'Temporary containers (docker run --rm) are left running and not backed up, as Docker deletes them when they stop: ';
        if (isset($left['made'])) {
            ABHelper::backupLog('New since the pre-run script started and without saved settings, so this run leaves them alone: ' . implode(', ', $left['made']));
        }
        if (isset($left['temporary'])) {
            ABHelper::backupLog($temporary . implode(', ', $left['temporary']));
        }
        if (isset($left['saved'])) {
            ABHelper::backupLog($temporary . implode(', ', $left['saved']) . '. To end this warning, set Skip stopping of container? to Yes on the ' . self::tab($settings) . ', so the backup happens while they run, or Skip? to Yes.', ABHelper::LOGLEVEL_WARN);
        }
        $unread = array_column($settings->scheduleContainers(array_map(fn($name) => ['Name' => $name], self::$unread)), 'Name');
        if ($unread = array_filter($unread, fn($name) => !self::skipped($settings, $name))) {
            self::fail('Docker lists these containers, but they could not be read, so they are not backed up: ' . implode(', ', $unread)
                . '. If every run says this, they may be damaged: remove them from Docker and install them again.');
        }
        return $handled;
    }

    /** Why this run does not handle $ct, else null: its stop could end what the pre-run script needs ('made'), or would make Docker delete it ('temporary', or 'saved' for one with saved settings that was there before the script) */
    private static function leftAlone(ABSettings $settings, array $ct): ?string {
        $made  = self::$before !== null && !isset(self::$before[$ct['Name']]);
        $saved = $settings->isSaved($ct['Name']);
        if ($made && !$saved) {
            return 'made';
        }
        if (!$ct['Temporary'] || $settings->getContainerSpecificSettings($ct['Name'])['dontStop'] === 'yes') {
            return null;
        }
        return $saved && !$made ? 'saved' : 'temporary';
    }

    /** The extra schedule's containers that Docker does not have and read() did not explain */
    public static function missing(ABSettings $settings, ?array $containers): array {
        return $containers === null ? [] : array_diff($settings->scheduleMissing($containers), array_keys(self::$before ?? []), self::$unread);
    }

    /** Fails a run that archived no container while one it should back up was missing, ended or left alone ($containers: from read(), $handled: from handled()): retention would count its set as a good one and delete the sets that hold it. False when it misses none, or failed already */
    public static function noneBackedUp(ABSettings $loaded, ABSettings $settings, ?array $containers, array $handled): bool {
        if (ABHelper::$archiveMade || ABHelper::$errorOccured || ABHelper::abortRequested()) {
            return false;
        }
        $there  = $settings->scheduleContainers(array_values(self::$before ?? $containers ?? [])); // saved or not; with a pre-run script, the ones from before it if Docker could be read then
        $known  = array_unique([...$settings->savedContainers(), ...array_column($there, 'Name')]);
        $missed = array_diff($known, array_diff(array_column($handled, 'Name'), ABHelper::$endedBeforeTurn));
        $all    = self::settings(clone $loaded, $settings->schedule, array_map(fn($name) => ['Name' => $name], $missed));
        $names  = implode(', ', array_filter($missed, fn($name) => self::wanted($all, $name)));
        if ($names === '') {
            return false;
        }
        $tab = self::tab($settings);
        self::fail(ABHelper::isDockerRunning()
            ? "This run backed up no container, though it should back up these: $names. If they are gone for good, a Save on the $tab ends this error. If they should not be backed up, set their Skip? to Yes there."
            : "Docker is not running, so these containers are not backed up: $names. If Docker is meant to be off, the Backup type Flash only ends this error; it backs up the flash drive alone.");
        return true;
    }

    /** Name => container as Docker has them now, past DockerClient's cache; null when Docker could not be read. Tried again while Docker's own list of names fails or has one that is not read */
    private static function now(): ?array {
        $dockerClient = new \DockerClient();
        for ($try = 1; ; $try++) {
            $dockerClient->flushCaches();
            $listed       = self::byName($dockerClient->getDockerContainers() ?: []);
            $now          = array_filter($listed, fn($ct) => $ct['Temporary'] !== null); // unknown counts as unread: a stop could delete it
            $names        = ABSettings::dockerNames();
            self::$unread = array_values(array_filter($names ?? array_column($listed, 'Name'), fn($name) => !isset($now[$name]) && !self::isGone($name)));
            if (($names !== null && !self::$unread) || $try === self::TRIES || !ABHelper::isDockerRunning()) {
                return $names === null && !$listed ? null : $now; // without the names, what DockerClient lists still counts
            }
            sleep(self::WAIT);
        }
    }

    /** DockerClient's $containers by name, without the ones that isEnding() says Docker is deleting, each with 'Temporary': whether Docker deletes it when it stops, null when its inspection failed. Before Unraid 7.4, DockerClient lists one it could not read with an empty name */
    private static function byName(array $containers): array {
        $byName = [];
        foreach (array_filter($containers, fn($ct) => (string)$ct['Name'] !== '') as $ct) {
            $details = (new \DockerClient())->getContainerDetails($ct['Name']);
            if (!ABHelper::isEnding($details)) {
                $byName[$ct['Name']] = $ct + ['Temporary' => isset($details['HostConfig']) ? !empty($details['HostConfig']['AutoRemove']) : null];
            }
        }
        return $byName;
    }

    /** True when Docker no longer has $name, is deleting it, or has it as dead, which Unraid 7.4 does not list */
    private static function isGone(string $name): bool {
        $ct = ABHelper::inspect($name);
        return $ct === null || !empty($ct['State']['Dead']) || ABHelper::isEnding($ct);
    }

    /** Whether this run should put $name in the backup */
    private static function wanted(ABSettings $settings, string $name): bool {
        return !self::skipped($settings, $name) && $settings->getContainerSpecificSettings($name)['skipBackup'] !== 'yes';
    }

    private static function skipped(ABSettings $settings, string $name): bool {
        return $settings->getContainerSpecificSettings($name)['skip'] === 'yes';
    }

    private static function tab(ABSettings $settings): string {
        return $settings->schedule === 'extra' ? 'Extra schedule tab' : 'Settings tab';
    }

    private static function fail(string $why): void {
        ABHelper::backupLog($why, ABHelper::LOGLEVEL_ERR);
        ABHelper::$errorOccured = true;
    }
}
