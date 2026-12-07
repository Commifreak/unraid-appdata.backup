<?php

namespace unraid\plugins\AppdataBackup;

/** Containers that use another container's network (Docker's container mode) lose it when that container stops: start them after it, restart the running ones */
class ABNetDeps {

    /** Starts waiting for their network container, as network container => [name => container] */
    private static array $waiting = [];

    /** Network containers whose start failed in this run, as name => true */
    private static array $notStarted = [];

    /** Before $container's start: null to start it now, true when it waits for its network container, false when that one did not start */
    public static function holdStart(array $container): ?bool {
        $network = self::networkMode(self::containers()[$container['Name']] ?? []);
        if ($network === null || !ABHelper::isStoppedByRun($network)) {
            return null;
        }
        if (isset(self::$notStarted[$network])) {
            self::reportNotStarted($container['Name'], $network);
            return false;
        }
        ABHelper::backupLog("Starting '{$container['Name']}' after '$network', whose network it uses.");
        self::$waiting[$network][$container['Name']] = $container;
        return true;
    }

    /** After $name's start: starts the containers waiting for it and restarts the running (not paused) ones, left on its old network; when it did not start, reports the waiting ones */
    public static function afterStart(string $name, bool $started): void {
        $waiting = self::$waiting[$name] ?? [];
        unset(self::$waiting[$name]);
        if (!$started) {
            self::$notStarted[$name] = true;
            foreach ($waiting as $container) {
                self::reportNotStarted($container['Name'], $name);
            }
            return;
        }
        unset(self::$notStarted[$name]);
        foreach ($waiting as $container) {
            ABHelper::startContainer($container);
        }
        $all = self::containers();
        if (!isset($all[$name])) { // it just started, so a list without it is a failed read
            ABHelper::backupLog("Docker's container list could not be read after '$name' started, so a container using its network may be left without one: restart those from the Docker tab.", ABHelper::LOGLEVEL_WARN);
            return;
        }
        foreach ($all as $ct) {
            if (self::networkMode($ct) === $name && !empty($ct['Running']) && empty($ct['Paused']) && !isset($waiting[$ct['Name']])) {
                self::restart($ct['Name'], $name);
            }
        }
    }

    /** Why $name cannot start when its network container is not running or gone, for the start failure's log line; null otherwise */
    public static function startFailure(string $name): ?string {
        $all = self::containers();
        if (!str_starts_with((string)($all[$name]['NetworkMode'] ?? ''), 'container:')) {
            return null;
        }
        $network = self::networkMode($all[$name]);
        if ($network === null) {
            return "The container whose network it uses no longer exists, as after an update. Open Unraid's Docker tab and accept its offer to rebuild it.";
        }
        return empty($all[$network]['Running']) ? "'$network', whose network it uses, is not running." : null;
    }

    /** Docker's containers as Unraid lists them, by name */
    private static function containers(): array {
        global $dockerClient;
        return array_column($dockerClient->getDockerContainers() ?: [], null, 'Name');
    }

    /** The container named by $ct's container network mode; null for another mode, or when Docker no longer has that container (Unraid shows container:???) */
    private static function networkMode(array $ct): ?string {
        $mode = (string)($ct['NetworkMode'] ?? '');
        return str_starts_with($mode, 'container:') && $mode !== 'container:???' ? substr($mode, strlen('container:')) : null;
    }

    private static function reportNotStarted(string $name, string $network): void {
        ABHelper::backupLog("'$name' was not started: '$network', whose network it uses, did not start.", ABHelper::LOGLEVEL_ERR);
    }

    private static function restart(string $dependent, string $network): void {
        global $dockerClient;
        $code = $dockerClient->restartContainer($dependent);
        if ($code !== true) {
            $said = is_string($code) ? " (Docker: $code)" : '';
            ABHelper::backupLog("Could not restart '$dependent'$said. It uses the network of '$network', which just restarted, so restart it from the Docker tab.", ABHelper::LOGLEVEL_WARN);
            return;
        }
        $hint = self::groupWouldHelp($dependent, $network) ? " To skip this restart, put '$dependent' and '$network' in one group." : '';
        ABHelper::backupLog("Restarted '$dependent': it uses the network of '$network', which just restarted.$hint");
    }

    /** True when Stop, backup, start handles $dependent in its own turn, outside $network's group: one group would stop and start the two together */
    private static function groupWouldHelp(string $dependent, string $network): bool {
        global $dockerContainers, $abSettings;
        if (($abSettings->backupMethod ?? '') !== 'oneAfterTheOther' || !in_array($dependent, array_column($dockerContainers ?? [], 'Name'), true)) {
            return false;
        }
        $settings = $abSettings->getContainerSpecificSettings($dependent);
        $sameGroup = $settings['group'] !== '' && $settings['group'] === $abSettings->getContainerSpecificSettings($network)['group'];
        return $settings['skip'] != 'yes' && $settings['dontStop'] != 'yes' && !$sameGroup;
    }
}
