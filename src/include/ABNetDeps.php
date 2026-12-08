<?php

namespace unraid\plugins\AppdataBackup;

/** Containers that use another container's network (Docker's container mode) lose it when that container stops: start them after it, restart the running ones */
class ABNetDeps {

    /** Starts waiting for their network container, as network container => [name => container] */
    private static array $waiting = [];

    /** Containers that will not start in this pass: their start failed, or the one whose network they use did not start; as name => true */
    private static array $notStarted = [];

    /** Containers a failed network container's error already named, as name => true */
    private static array $reported = [];

    /** Before $container's start: null to start it now, true when it waits for its network container, false when that one did not start and Docker does not list it running */
    public static function holdStart(array $container): ?bool {
        $all     = self::containers();
        $now     = $all[$container['Name']] ?? ['NetworkMode' => 'container:???'];
        $network = self::networkMode(($now['NetworkMode'] ?? '') === 'container:???' ? self::atRunStart($container['Name']) : $now); // ??? also when Unraid's docker inspect of it failed
        if ($network === null || !ABHelper::isStoppedByRun($network)) {
            return null;
        }
        if (isset(self::$notStarted[$network])) {
            if (!empty($all[$network]['Running'])) { // started outside the run after its failed start
                ABHelper::backupLog("Starting '{$container['Name']}': '$network', whose network it uses, did not start in this run but runs now.");
                return null;
            }
            if (!isset(self::$reported[$container['Name']])) {
                ABHelper::backupLog("'{$container['Name']}' was not started: '$network', whose network it uses, did not start.", ABHelper::LOGLEVEL_ERR);
                self::reportNetworkDown($container['Name']); // as for a failed start: the ones on its network are not held for it
            }
            return false;
        }
        ABHelper::backupLog("Starting '{$container['Name']}' after '$network', whose network it uses.");
        self::$waiting[$network][$container['Name']] = $container;
        return true;
    }

    /** Before the pass that starts again what an aborted run stopped: a network container that failed is tried again, so its dependents wait for it again */
    public static function forgetFailures(): void {
        self::$notStarted = [];
        self::$reported   = [];
    }

    /** After $name's start: starts the containers waiting for it and restarts the running ones, left on its old network; when it did not start, reports both */
    public static function afterStart(string $name, bool $started): void {
        if (!$started) {
            self::reportNetworkDown($name);
            return;
        }
        $waiting = self::$waiting[$name] ?? [];
        unset(self::$waiting[$name]);
        self::restartDependents($name, $waiting);
    }

    /** In the run's start order: starts $waiting, held for $name, and restarts the running containers on $name's network, which just restarted, each restart followed by the ones on its network */
    private static function restartDependents(string $name, array $waiting = [], bool $chained = false): void {
        global $dockerClient;
        $all = self::containers();
        if (!isset($all[$name])) { // it just started, so a list without it is a failed read
            ABHelper::backupLog("Docker's container list could not be read after '$name' started, so a container using its network may be left without one: restart those from the Docker tab.", ABHelper::LOGLEVEL_WARN);
            $all = []; // the held ones still start
        }
        foreach (self::inStartOrder($waiting + self::runningOn($name, $all)) as $ct) {
            if (isset($waiting[$ct['Name']])) {
                ABHelper::setCurrentContainerName($ct); // its lines go under its own name
                ABHelper::startContainer($ct);
                ABHelper::setCurrentContainerName(['Name' => $name, 'isGroup' => false]);
                continue;
            }
            $now = $dockerClient->getContainerDetails($ct['Name'])['State'] ?? $ct; // earlier restarts and delays take time; the list's answer if this read fails
            if (empty($now['Running'])) {
                ABHelper::backupLog("Not restarting '{$ct['Name']}': it stopped after the container list was read.", ABHelper::LOGLEVEL_DEBUG);
            } elseif (!empty($now['Paused'])) {
                ABHelper::backupLog("'{$ct['Name']}' is paused. It uses the network of '$name', which just restarted, so restart '{$ct['Name']}' after unpausing it" . self::andThen($ct['Name'], $all) . '.', ABHelper::LOGLEVEL_WARN);
            } elseif (self::restart($ct['Name'], $name, !$chained)) {
                self::restartDependents($ct['Name'], [], true); // Docker allows a chain: one on this one's network stays on the old one
            }
        }
    }

    /** One error for every container $name's failed start leaves without a network: stopped by the run (held now or reached later) and running, and the ones behind those */
    private static function reportNetworkDown(string $name): void {
        $all  = self::containers();
        $down = [];
        for ($next = [$name]; $next;) {
            $on = [];
            foreach ($next as $network) {
                self::$notStarted[$network] = true; // one reached later is not held for it
                $on = array_merge($on, self::stoppedOn($network, $all));
            }
            $down = array_merge($down, $on);
            $next = $on;
        }
        $later = array_merge(...array_map(fn($ct) => self::chain($ct, $all), $down));
        $up    = self::chain($name, $all);
        $said  = [];
        if ($down) {
            $said[] = 'Not started: ' . self::names($down) . '.';
        }
        if ($later) {
            $said[] = 'Once those run, restart these in this order: ' . self::names($later) . '.';
        }
        if ($up) {
            $said[] = "Restart these once '$name' runs, in this order: " . self::names($up) . '.';
        }
        if (!$all) {
            $said[] = "Docker's container list could not be read, so running containers that use its network are not listed: restart those once '$name' runs.";
        }
        if (!$said) {
            return;
        }
        self::$reported += array_fill_keys($down, true);
        ABHelper::backupLog("'$name' did not start, so the containers that use its network have none. " . implode(' ', $said), ABHelper::LOGLEVEL_ERR);
    }

    /** The containers on $network's network that wait for it or that the run stopped, no longer held: none can start while it is down */
    private static function stoppedOn(string $network, array $all): array {
        $held = array_keys(self::$waiting[$network] ?? []);
        unset(self::$waiting[$network]);
        return array_values(array_unique(array_merge($held, array_keys(array_filter($all, fn($ct) => self::networkMode($ct) === $network && ABHelper::isStoppedByRun($ct['Name']))))));
    }

    /** The running (or paused) containers on $name's network */
    private static function runningOn(string $name, array $all): array {
        return array_filter($all, fn($ct) => self::networkMode($ct) === $name && !empty($ct['Running']));
    }

    /** $byName in the run's start order; the ones outside the run after them, in their own order */
    private static function inStartOrder(array $byName): array {
        return array_replace(array_intersect_key(array_flip(self::startOrder()), $byName), $byName);
    }

    /** The run's containers in the order it starts them, skipped ones in their place: sorted and grouped as backup.php and resolveContainer do */
    private static function startOrder(): array {
        global $dockerContainers, $abSettings;
        if (!$abSettings) {
            return []; // restore.php: no run settings, so Docker's list order stands
        }
        $order = [];
        foreach (ABHelper::sortContainers($dockerContainers ?: [], $abSettings->containerOrder, false, false) as $ct) {
            $members = $ct['isGroup'] ? ABHelper::sortContainers($dockerContainers ?: [], $abSettings->containerGroupOrder[$ct['Name']] ?? [], false, false, $abSettings->getContainerGroups($ct['Name'])) : [$ct];
            $order   = array_merge($order, array_column($members, 'Name'));
        }
        return $order;
    }

    /** The running containers on $name's network, each followed by the ones on its network: the order restartDependents restarts them in */
    private static function chain(string $name, array $all): array {
        $found = [];
        foreach (array_keys(self::inStartOrder(self::runningOn($name, $all))) as $on) {
            $found = array_merge($found, [$on], self::chain($on, $all)); // a container has one network mode, so this is a tree
        }
        return $found;
    }

    /** ", then 'a', 'b'" for the containers chained behind $name, which its restart does not reach; '' when there are none */
    private static function andThen(string $name, array $all): string {
        $chain = self::chain($name, $all);
        return $chain ? ', then ' . self::names($chain) : '';
    }

    private static function names(array $names): string {
        return implode(', ', array_map(fn($n) => "'$n'", $names));
    }

    /** Why $name, refused with Docker's $code, cannot start when its network container is not running or Unraid cannot name it, for the start failure's log line; null otherwise */
    public static function startFailure(string $name, string $code): ?string {
        $all = self::containers();
        if (!str_starts_with((string)($all[$name]['NetworkMode'] ?? ''), 'container:')) {
            return null;
        }
        $network = self::networkMode($all[$name]);
        if ($network === null) {
            return "Code: $code. Unraid cannot name the container whose network it uses: if that container was removed or recreated, as by an update, open Unraid's Docker tab and accept its offer to rebuild '$name'."; // ??? also when its docker inspect failed
        }
        return empty($all[$network]['Running']) ? "'$network', whose network it uses, is not running." : null;
    }

    /** $name as Docker listed it when the run began, for a list read now that lacks it or shows container:??? for it */
    private static function atRunStart(string $name): array {
        global $dockerContainers;
        ABHelper::backupLog("Docker's container list now lacks '$name' or cannot name its network container: its network mode is taken from the list read when the run began.", ABHelper::LOGLEVEL_DEBUG);
        return array_column($dockerContainers ?: [], null, 'Name')[$name] ?? [];
    }

    /** Docker's containers as Unraid lists them now, by name */
    private static function containers(): array {
        global $dockerClient;
        $dockerClient->flushCaches(); // Unraid keeps one list per process: a start from the Docker tab, or a failed read, would stick
        return array_column($dockerClient->getDockerContainers() ?: [], null, 'Name');
    }

    /** The container named by $ct's container network mode; null for another mode, or when Unraid cannot name that container (container:???: gone, or its docker inspect failed) */
    private static function networkMode(array $ct): ?string {
        $mode = (string)($ct['NetworkMode'] ?? '');
        return str_starts_with($mode, 'container:') && $mode !== 'container:???' ? substr($mode, strlen('container:')) : null;
    }

    /** $tip: say when one group would save the restart (never in a chain, where the first network container restarts them all) */
    private static function restart(string $dependent, string $network, bool $tip): bool {
        global $dockerClient;
        $code = $dockerClient->restartContainer($dependent);
        if ($code !== true) {
            $said = is_string($code) ? " (Docker: $code)" : '';
            ABHelper::backupLog("Could not restart '$dependent'$said. It uses the network of '$network', which just restarted, so restart it from the Docker tab" . self::andThen($dependent, self::containers()) . '.', ABHelper::LOGLEVEL_ERR); // down or on the old network either way: an error notifies under Errors only too
            return false;
        }
        $hint = $tip && self::groupWouldHelp($dependent, $network) ? " To skip this restart, put '$dependent' and '$network' in one group." : '';
        ABHelper::backupLog("Restarted '$dependent': it uses the network of '$network', which just restarted.$hint");
        if ($delay = ABHelper::autostartDelay($dependent)) { // as after the run's own starts
            ABHelper::backupLog("'$dependent' has a delay set, waiting $delay seconds before carrying on");
            sleep($delay);
        }
        return true;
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
