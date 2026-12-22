<?php

namespace unraid\plugins\AppdataBackup;

/** The updates a run installs after a container's backup: update_container, retried while it leaves the container untouched, and its report */
class ABUpdate {

    /** How often install() runs update_container when it leaves the container untouched (e.g. the registry refused the pull) */
    const ATTEMPTS = 3;

    /** Seconds between those attempts */
    const RETRY_DELAY = 10;

    /** Installs the update planned for $name, unless its backup just failed: then there would be no fresh backup to go back to */
    public static function afterBackup($name, $backedUp) {
        global $dockerUpdateList;
        if (!in_array($name, $dockerUpdateList)) {
            return;
        }
        if (!$backedUp || in_array($name, ABMounts::$unread, true)) {
            ABHelper::backupLog("Not updating $name: its backup failed, so there would be no fresh backup to go back to.", ABHelper::LOGLEVEL_WARN);
            return;
        }
        self::install($name);
    }

    /** Runs update_container for $name, up to ATTEMPTS times while it leaves the container untouched, and logs the outcome; afterBackup() is the run's way in */
    public static function install($name) {
        global $dockerClient;
        ABHelper::backupLog("Installing planned update for $name...");
        $before      = $dockerClient->getContainerDetails($name);
        $imageBefore = $before['Image'] ?? null;
        $idBefore    = $before['Id'] ?? null;
        $statuses    = self::statuses();

        for ($attempt = 1; ; $attempt++) {
            $output = $resultcode = null;
            exec(ABSettings::DOCKER_SCRIPTS . '/update_container ' . escapeshellarg($name) . ' 2>&1', $output, $resultcode);
            ABHelper::backupLog(ABHelper::dump("update_container return (attempt $attempt): $resultcode, output", $output), ABHelper::LOGLEVEL_DEBUG);

            // update_container removes and recreates the container, so Docker's 404 means the recreate failed.
            $dockerClient->flushCaches();
            $after = $dockerClient->getContainerDetails($name);
            if (ABHelper::isGone($after)) {
                ABHelper::backupLog("Updating '$name' failed: the container no longer exists!", ABHelper::LOGLEVEL_ERR);
                ABNetDeps::removed($name, $before); // in snapshot mode it already ran, so no later start reports the ones on its network
                return;
            }

            // update_container leaves the container untouched (same ID and image) when Docker streams a pull error or will not remove it (exit 0), and with webgui#2839
            // on any failed pull (exit 1): retried. Without #2839 an error before the stream recreates it from the old image (webgui#2816).
            $imageAfter = $after['Image'] ?? null;
            $idAfter    = $after['Id'] ?? null;
            ABHelper::backupLog("Image of '$name' before the update: " . ($imageBefore ?? 'unreadable') . ", after: " . ($imageAfter ?? 'unreadable') . "; container recreated: " . ($idBefore !== null && $idAfter !== null ? ($idBefore === $idAfter ? 'no' : 'yes') : 'unknown'), ABHelper::LOGLEVEL_DEBUG);
            if (!self::untouched($resultcode, $before, $after) || $attempt >= self::ATTEMPTS) {
                break;
            }
            if (!ABHelper::abortRequested()) {
                // Info: a warning can notify, even when the next attempt works.
                ABHelper::backupLog("Updating '$name': update_container left it untouched (attempt $attempt of " . self::ATTEMPTS . "), trying again in " . self::RETRY_DELAY . " seconds...");
                sleep(self::RETRY_DELAY);
            }
            if (ABHelper::abortRequested()) {
                ABHelper::backupLog("Not trying the update of '$name' again: abort requested. It still has the old image.");
                return;
            }
        }
        // update_container records the status under its template's image name, which the recreated container carries
        self::report($name, $resultcode, $before, $after, self::pulledUpToDate($after['Config']['Image'] ?? null, $statuses));
        ABNetDeps::updated($name, $before, $after);
    }

    /** Whether update_container's run left the container as it was ($before and $after: Docker's inspect of it): exit 0 or 1, the same Id and image */
    private static function untouched($resultcode, $before, $after) {
        $imageBefore = $before['Image'] ?? null;
        $idBefore    = $before['Id'] ?? null;
        return in_array($resultcode, [0, 1], true) && $imageBefore !== null && $imageBefore === ($after['Image'] ?? null) && $idBefore !== null && $idBefore === ($after['Id'] ?? null);
    }

    /** Unraid's update status of the image the update pulled; a true counts only when this update changed the image's entry, as a pull that fails before it begins writes nothing (webgui#2816) */
    private static function pulledUpToDate($imageName, $statusesBefore) {
        $upToDate = $imageName !== null ? (new \DockerUpdate())->getUpdateStatus($imageName) : null;
        $key      = $imageName !== null ? \DockerUtil::ensureImageTag($imageName) : null;
        $after    = self::statuses();
        // a true counts only with its entry in both reads: a read while Unraid rewrites the file comes back empty
        $changed  = $key !== null && isset($statusesBefore[$key], $after[$key]) && $after[$key] !== $statusesBefore[$key];
        ABHelper::backupLog("Unraid's update status of '" . ($imageName ?? 'unreadable') . "' after the update: " . var_export($upToDate, true) . ", changed during it: " . ($changed ? 'yes' : 'no'), ABHelper::LOGLEVEL_DEBUG);
        // an unchanged true is not this pull's: another container's pull of the same image may have written it
        return $upToDate === true && !$changed ? null : $upToDate;
    }

    /** Unraid's stored update status of every image, by image name with its tag */
    private static function statuses() {
        global $dockerManPaths;
        return \DockerUtil::loadJSON($dockerManPaths['update-status'] ?? '');
    }

    /** Logs the outcome of install()'s last attempt ($before and $after: Docker's inspect of the container), and notifies as the log level and the update notification setting ask */
    private static function report($name, $resultcode, $before, $after, $upToDate) {
        global $abSettings;
        if (self::untouched($resultcode, $before, $after)) {
            ABHelper::backupLog("Updating '$name' failed: update_container left it untouched " . self::ATTEMPTS . " times" . ($resultcode != 0 ? " (exit code $resultcode)" : '') . ", so it still has the old image. Usually the registry refused the pull or could not be reached; otherwise Docker could not remove the old container.", ABHelper::LOGLEVEL_ERR, true, false, "Update failed: the image could not be pulled, or Docker could not remove the old container.");
            return;
        }
        if ($resultcode != 0) {
            ABHelper::backupLog("Updating '$name' failed: update_container returned $resultcode!", ABHelper::LOGLEVEL_ERR);
            return;
        }
        $imageBefore = $before['Image'] ?? null;
        $imageAfter  = $after['Image'] ?? null;
        if ($imageBefore === null || $imageAfter === null) {
            ABHelper::backupLog("Cannot tell whether the update of '$name' worked: its image cannot be read!", ABHelper::LOGLEVEL_WARN);
            return;
        }
        if ($imageBefore === $imageAfter) {
            self::reportSameImage($name, $upToDate);
            return;
        }
        ABHelper::backupLog("'$name' updated.");

        if ($abSettings->updateLogWanted == 'yes') {
            ABHelper::notify("Appdata Backup", "Container '$name' updated!", "Container '$name' was successfully updated during this backup run!");
        }
    }

    /** Same image after the update: update_container marks the image up to date only when its pull reports a digest */
    private static function reportSameImage($name, $upToDate) {
        if ($upToDate === true) {
            ABHelper::backupLog("'$name' had no newer image: the registry's image for its tag is the one it already runs, so it was recreated from the same image.");
            return;
        }
        if ($upToDate === false) {
            ABHelper::backupLog("Updating '$name' may have failed: it still runs the same image and Unraid still lists an update for it. Either the pull failed before it began (is the registry reachable?) or the registry published a newer image during the update.", ABHelper::LOGLEVEL_ERR);
            return;
        }
        ABHelper::backupLog("Updating '$name' failed: it still runs the same image! Either the pull failed before it began (is the registry reachable?) or there was no newer image.", ABHelper::LOGLEVEL_ERR);
    }
}
