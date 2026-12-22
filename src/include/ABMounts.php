<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABHelper.php';

/** What a container maps from the host, with the Docker Mounts (docker run --mount, some Compose forms) that Unraid's container list leaves out */
class ABMounts {

    /** Container => what of() found, so a page's tabs and a run's plan ask Docker once */
    private static array $read = [];

    /** Names of the containers whose Mounts could not be read: their backup may lack a folder */
    public static array $unread = [];

    /** Every host path and Docker volume name in $container's Volumes and Mounts, as it was typed */
    public static function sources(array $container): array {
        return [...array_map(fn($volume) => explode(':', $volume)[0], $container['Volumes'] ?? []), ...self::of($container['Name'])];
    }

    /** The folders and named Docker volumes given to $name as Mounts; [] and a failed run when Docker cannot be read or no longer has it */
    public static function of(string $name): array {
        return self::$read[$name] ??= self::read($name);
    }

    private static function read(string $name): array {
        $ct = ABHelper::inspect($name); // by name: the run can recreate a container, which changes its Id (ABNetDeps)
        if (!$ct) {
            ABHelper::backupLog("This container's Docker mounts could not be read, so a folder given to it that way is not backed up!", ABHelper::LOGLEVEL_ERR);
            ABHelper::$errorOccured = true; // the set may lack a folder, so retention must keep the older ones
            self::$unread[]         = $name;
            return [];
        }
        // HostConfig's, not the top-level Mounts: those also hold the folders of other containers (--volumes-from)
        $mounts = array_filter($ct['HostConfig']['Mounts'] ?? [], fn($mount) => in_array($mount['Type'], ['bind', 'volume'], true));
        return array_column($mounts, 'Source'); // an anonymous volume has none
    }
}
