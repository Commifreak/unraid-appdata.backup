<?php

namespace unraid\plugins\AppdataBackup;

/** Containers that use another container's network (Docker's container mode) lose it when that container stops: start them after it, restart the running ones, rebuild them when the run recreates it */
class ABNetDeps {

    /** Unraid's script that recreates a container from its template (6.12.4 and later) */
    private const REBUILD = ABSettings::DOCKER_SCRIPTS . '/rebuild_container';
    /** docker run's on/off switches (29.9 --help): any other option written without = takes the next word as its value */
    private const SWITCHES = ['--detach', '--help', '--init', '--interactive', '--no-healthcheck', '--oom-kill-disable', '--privileged', '--publish-all', '--quiet', '--read-only', '--rm', '--sig-proxy', '--tty', '--use-api-socket'];

    /** Starts waiting for their network container, as network container => [name => container] */
    private static array $waiting = [];

    /** Containers that will not start in this pass: their start failed, their update left them stopped or removed, or the one whose network they use did not start; as name => what happened */
    private static array $notStarted = [];

    /** Containers a failed network container's error already named, as name => true */
    private static array $reported = [];

    /** Containers reportNetworkDown already reported, as name => the verb it said: only a rebuild after a restart is said again */
    private static array $downSaid = [];

    /** Containers this run recreated or tried to (update or rebuild), as old Id (or its first 12 characters) => name: stale() asks Docker whether that Id is gone */
    private static array $recreated = [];

    /** byId's answers, as name => network container: one inspect and one debug line each */
    private static array $named = [];

    /** True once the missing rebuild_container script was reported as an error: one alert for the one cause */
    private static bool $noScriptSaid = false;

    /** Before $container's start: null to start it now, true when it waits for its network container, false when that one did not start and Docker does not list it running, or its rebuild failed */
    public static function holdStart(array $container): ?bool {
        $name    = $container['Name'];
        $all     = self::containers();
        $network = self::networkMode($all[$name] ?? ['Name' => $name, 'NetworkMode' => 'container:???']); // missing from the list: byId asks Docker
        if ($network === null) {
            return null;
        }
        $down    = self::$notStarted[$network] ?? null;
        $outside = $down !== null && !empty($all[$network]['Running']); // started outside the run after the run reported it down
        if ($down !== null && !$outside) { // stopped by the run or not: the run already said it is down
            if (!isset(self::$reported[$name])) {
                ABHelper::backupLog("'$name' was not started: '$network', whose network it uses, $down.", ABHelper::LOGLEVEL_ERR);
                self::reportNetworkDown($name); // as for a failed start: the ones on its network are not held for it
            }
            return false;
        }
        if (!ABHelper::isStoppedByRun($network) || $outside) {
            $stale = self::stale($name, $network);
            if ($stale === null) {
                self::unsure($name, $network); // its start shows Docker's answer
            }
            if (!$stale || self::rebuild($name, $network, false)) {
                if ($outside) {
                    ABHelper::backupLog("Starting '$name': '$network', whose network it uses, did not start in this run but runs now.");
                }
                return null;
            }
            self::reportNetworkDown($name, 'rebuild');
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
        self::$downSaid   = [];
    }

    /** After $name's start: starts the containers waiting for it and restarts (or rebuilds) the running ones, left on its old network; when it did not start, reports both */
    public static function afterStart(string $name, bool $started): void {
        if (!$started) {
            self::reportNetworkDown($name);
            return;
        }
        $waiting = self::$waiting[$name] ?? [];
        unset(self::$waiting[$name]);
        self::restartDependents($name, $waiting);
    }

    /** After the run's update of $name ($before/$after: Docker's inspect): a new Id leaves the containers on its network on the old one. Running again: the running ones are rebuilt now. Stopped: after its start, or, when no start of the run is to come (it ran before, or its start already failed), an error says to rebuild them */
    public static function updated(string $name, ?array $before, ?array $after): void {
        $all = self::containers();
        $old = self::idBefore($name, $before);
        $id  = $after['Id'] ?? $all[$name]['Id'] ?? null; // its inspect failed: the list's
        if ($old === null || ($id !== null && (str_starts_with($id, $old) || str_starts_with($old, $id)))) {
            return; // untouched
        }
        self::$recreated[$old] = $name; // an unknown Id counts too: stale() asks Docker
        $running = $after['State']['Running'] ?? $all[$name]['Running'] ?? null;
        if ($running === null) {
            ABHelper::backupLog("Docker could not be read after the update of '$name', so the running containers on its network were not checked: if one cannot reach anything, rebuild it from the Docker tab.", ABHelper::LOGLEVEL_WARN);
            return;
        }
        if ($running && (!$all || self::chain($name, $all, true))) { // a failed read: restartDependents says so
            self::waitDelay($name); // as the run's own start does before the next, the ones the run stopped included
            self::restartDependents($name);
        } elseif (!$running && (!empty($before['State']['Running']) || isset(self::$downSaid[$name]))) { // no later start of the run reports the ones on its network
            self::reportNetworkDown($name, 'rebuild', 'is not running after its update recreated it');
        }
    }

    /** After the run's update of $name removed it and did not create it again: the containers on its network are left on its old Id */
    public static function removed(string $name, ?array $before): void {
        global $allContainers;
        if (!array_filter($allContainers ?: [], fn($ct) => self::target((string)($ct['NetworkMode'] ?? '')) !== null)) {
            return; // none, in or out of the schedule, used another's network when the run began; a list now empty would read as a failed one
        }
        $old = self::idBefore($name, $before);
        if ($old !== null) {
            self::$recreated[$old] = $name; // once it is back, only a rebuild moves them onto its new Id
        }
        self::reportNetworkDown($name, 'rebuild', 'was removed by its update and not created again');
    }

    /** $name's Id before the run's update: Docker's inspect, else Unraid's list read when the run began (its first 12 characters) */
    private static function idBefore(string $name, ?array $before): ?string {
        global $dockerContainers;
        return $before['Id'] ?? array_column($dockerContainers ?: [], 'Id', 'Name')[$name] ?? null;
    }

    /** In the run's start order: starts $waiting, held for $name, and restarts the running containers on $name's network, which just restarted (rebuilds them if this run recreated it), each followed by the ones on its network */
    private static function restartDependents(string $name, array $waiting = [], bool $chained = false): void {
        global $dockerClient;
        $all = self::containers();
        if (!isset($all[$name])) { // it just started, so a list without it is a failed read
            $fix = in_array($name, self::$recreated, true) ? "on its old one: rebuild those from the Docker tab (one with no usable Unraid template: recreate it the way it was made)" : 'without one: restart those from the Docker tab';
            ABHelper::backupLog("Docker's container list could not be read after '$name' started, so a container using its network may be left $fix.", ABHelper::LOGLEVEL_WARN);
            $all = []; // the held ones still start
        }
        foreach (self::inStartOrder($waiting + self::runningOn($name, $all)) as $ct) {
            if (isset($waiting[$ct['Name']])) {
                ABHelper::setCurrentContainerName($ct); // its lines go under its own name
                ABHelper::startContainer($ct);
                ABHelper::setCurrentContainerName(['Name' => $name, 'isGroup' => false]);
                continue;
            }
            $now   = $dockerClient->getContainerDetails($ct['Name'])['State'] ?? $ct; // earlier restarts and delays take time; the list's answer if this read fails
            $stale = self::stale($ct['Name'], $name);
            if (empty($now['Running'])) {
                ABHelper::backupLog("Not restarting '{$ct['Name']}': it stopped after the container list was read.", ABHelper::LOGLEVEL_DEBUG);
            } elseif (!empty($now['Paused'])) {
                $fix = $stale !== false ? 'which this run recreated: after unpausing it, ' . self::rebuildHow($ct['Name']) : "which just restarted, so restart '{$ct['Name']}' after unpausing it";
                ABHelper::backupLog("'{$ct['Name']}' is paused. It uses the network of '$name', $fix" . self::andThen($ct['Name'], $all) . '.', ABHelper::LOGLEVEL_WARN);
            } elseif ($stale === null) {
                self::unsure($ct['Name'], $name);
            } elseif ($stale ? self::rebuild($ct['Name'], $name, true) : self::restart($ct['Name'], $name, !$chained)) {
                self::restartDependents($ct['Name'], [], true); // Docker allows a chain: one on this one's network stays on the old one
            }
        }
    }

    /** One error for every container $name's failed start (or, as $what says, its removal) leaves without a network: stopped by the run (held now or reached later) and running, and the ones behind those; $verb: what those need once it runs, a rebuild when this run recreated it (or failed to rebuild it), else a restart */
    private static function reportNetworkDown(string $name, ?string $verb = null, string $what = 'did not start'): void {
        $verb ??= in_array($name, self::$recreated, true) ? 'rebuild' : 'restart';
        if (in_array(self::$downSaid[$name] ?? null, ['rebuild', $verb], true)) {
            return; // a failed start after the update removed it, say: nothing new
        }
        self::$downSaid[$name] = $verb;
        $all  = self::containers();
        $down = [];
        for ($next = [$name]; $next;) {
            $on = [];
            foreach ($next as $network) {
                self::$notStarted[$network] = $network === $name ? $what : (self::$notStarted[$network] ?? 'did not start'); // one reached later is not held for it
                $on = array_merge($on, self::stoppedOn($network, $all));
            }
            $down = array_merge($down, $on);
            $next = $on;
        }
        $later = array_merge(...array_map(fn($ct) => self::chain($ct, $all), $down));
        $up    = array_values(array_diff(self::chain($name, $all, true), $down, $later)); // a stopped one behind a running one starts on it, and needs the same once it is fixed
        if ($verb === 'rebuild') { // each rebuild gives its container a new Id: the ones not started need one too, before the ones behind them
            [$up, $later] = [array_merge($down, $later, $up), []];
        }
        $said  = [];
        if ($down) {
            $said[] = 'Not started: ' . self::names($down) . '.';
        }
        if ($later) {
            $said[] = "Once those run, $verb these in this order: " . self::names($later) . '.';
        }
        if ($up) {
            $said[] = ucfirst($verb) . " these once '$name' runs, in this order: " . self::names($up) . '.';
        }
        if (!$all) {
            $said[] = "Docker's container list could not be read, so running containers that use its network are not listed: $verb those once '$name' runs.";
        }
        if (!$said) {
            return;
        }
        self::$reported += array_fill_keys($down, true);
        ABHelper::backupLog("'$name' $what, so the containers that use its network have none. " . implode(' ', $said), ABHelper::LOGLEVEL_ERR);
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

    /** The running containers on $name's network (and, with $stopped, the ones the run stopped), each followed by the ones on its network, in the run's start order at each level */
    private static function chain(string $name, array $all, bool $stopped = false): array {
        $on    = $stopped ? array_filter($all, fn($ct) => self::networkMode($ct) === $name && (!empty($ct['Running']) || ABHelper::isStoppedByRun($ct['Name']))) : self::runningOn($name, $all);
        $found = [];
        foreach (array_keys(self::inStartOrder($on)) as $dep) {
            $found = array_merge($found, [$dep], self::chain($dep, $all, $stopped)); // a container has one network mode, so this is a tree
        }
        return $found;
    }

    /** ", then 'a', 'b'" for the containers chained behind $name, which its restart does not reach; '' when there are none */
    private static function andThen(string $name, array $all): string {
        $chain = self::chain($name, $all);
        return $chain ? ', then ' . self::names($chain) : '';
    }

    /** ", then rebuild 'a', 'b'$where" for the containers behind a rebuilt one; '' when there are none */
    private static function thenRebuild(array $behind, string $where = ''): string {
        return $behind ? ', then rebuild ' . self::names($behind) . $where : '';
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
            return "Code: $code. Unraid cannot name the container whose network it uses: if that container was removed or recreated, as by an update, " . self::rebuildHow($name) . '.'; // also when Docker's inspect failed
        }
        return empty($all[$network]['Running']) ? "'$network', whose network it uses, is not running." : null;
    }

    /** $name as Docker listed it when the run began, for a list read now that lacks it or shows container:??? for it */
    private static function atRunStart(string $name): array {
        global $allContainers;
        ABHelper::backupLog("Docker's container list now lacks '$name' or cannot name its network container: its network mode is taken from the list read when the run began.", ABHelper::LOGLEVEL_DEBUG);
        return array_column($allContainers ?: [], null, 'Name')[$name] ?? [];
    }

    /** Docker's containers as Unraid lists them now, by name */
    private static function containers(): array {
        global $dockerClient;
        $dockerClient->flushCaches(); // Unraid keeps one list per process: a start from the Docker tab, or a failed read, would stick
        return array_column($dockerClient->getDockerContainers() ?: [], null, 'Name');
    }

    /** The container named by $ct's container network mode; for container:??? (Unraid's docker inspect of it failed, or it is gone) the one byId finds; null for another mode, or when none is found */
    private static function networkMode(array $ct): ?string {
        $target = self::target((string)($ct['NetworkMode'] ?? ''));
        return $target === '???' ? self::byId($ct['Name'] ?? '') : $target;
    }

    /** What a container network mode names (a name, an Id, or Unraid's ???); null for another mode */
    private static function target(string $mode): ?string {
        return str_starts_with($mode, 'container:') ? substr($mode, strlen('container:')) : null;
    }

    /** The container holding the Id $name's network mode points at, or the one this run recreated from it; when Docker cannot be read, the one the list read when the run began names; null when none names one */
    private static function byId(string $name): ?string {
        if (isset(self::$named[$name])) {
            return self::$named[$name];
        }
        $id = self::networkId($name);
        if ($id === false) {
            return self::runStartNetwork($name); // not kept: the next read may name it by its Id
        }
        $found = $id === null ? '' : self::recreatedFrom($id);
        if ($found === null) {
            $ct = self::inspect($id);
            if ($ct === false) {
                return self::runStartNetwork($name); // as above
            }
            $found = ltrim((string)($ct['Name'] ?? ''), '/');
        }
        if ($found === '') {
            return null;
        }
        ABHelper::backupLog("Unraid cannot name the network container of '$name': by its Id, it is '$found'.", ABHelper::LOGLEVEL_DEBUG);
        return self::$named[$name] = $found;
    }

    /** The Id of the container whose network $name uses, as Docker stores it; null for another mode or a gone container; false when Docker could not be read */
    private static function networkId(string $name): string|false|null {
        $ct = self::inspect($name);
        return $ct === false ? false : self::target((string)($ct['HostConfig']['NetworkMode'] ?? ''));
    }

    /** Docker's inspect of $name (or an Id); null when Docker has no such container, false when it could not be read */
    private static function inspect(string $name): array|false|null {
        global $dockerClient;
        $ct = $dockerClient->getContainerDetails($name);
        if (isset($ct['Id'])) {
            return $ct;
        }
        return ABHelper::isGone($ct) ? null : false;
    }

    /** The container whose network $name used when the run began, as the list read then names it; null when it named none */
    private static function runStartNetwork(string $name): ?string {
        $then = self::target((string)(self::atRunStart($name)['NetworkMode'] ?? ''));
        return $then !== '???' ? $then : null;
    }

    /** True when $name still uses the network of $network, which this run recreated, by an Id Docker no longer has: only a rebuild moves it onto the new one; null when Docker could not be read to tell */
    private static function stale(string $name, string $network): ?bool {
        if (!in_array($network, self::$recreated, true)) {
            return false;
        }
        $id = self::networkId($name);
        if ($id === false) {
            return null;
        }
        if ($id === null || self::recreatedFrom($id) === null) {
            return false;
        }
        $old = self::inspect($id);
        return $old === false ? null : $old === null;
    }

    /** The warning for a container stale() could not judge: a rebuild is the fix if it is still on the old network */
    private static function unsure(string $name, string $network): void {
        ABHelper::backupLog("Docker could not be read to tell whether '$name' still uses the network of '$network' from before this run recreated it. If '$name' cannot start or reach anything, " . self::rebuildHow($name) . self::andThen($name, self::containers()) . '.', ABHelper::LOGLEVEL_WARN);
    }

    /** The container this run recreated from the Id $id, or null */
    private static function recreatedFrom(string $id): ?string {
        foreach (self::$recreated as $old => $name) {
            if ($id !== '' && str_starts_with($id, (string)$old)) {
                return $name;
            }
        }
        return null;
    }

    /** Recreates $dependent from its template onto $network's new container with Unraid's rebuild_container, as the Docker tab's rebuild does; $run: it ran before (see matchState) */
    private static function rebuild(string $dependent, string $network, bool $run): bool {
        global $dockerClient;
        $all    = self::containers();
        $behind = self::chain($dependent, $all); // read first: once a rebuild fails, nothing points at it any more
        $then   = $behind ? ', then ' . self::names($behind) : '';
        $how    = self::rebuildHow($dependent);
        $fix    = "It uses the network of '$network', which this run recreated, so $how$then.";
        $target = self::ready($dependent, $network, $run, $fix, "$how$then", $behind);
        if (!is_array($target)) {
            return $target;
        }
        $old = $dockerClient->getContainerDetails($dependent)['Id'] ?? $all[$dependent]['Id'] ?? null; // Unraid's list holds the first 12 characters
        exec(escapeshellarg(self::REBUILD) . ' ' . escapeshellarg($dependent) . ' 2>&1', $output, $exit); // it always starts the new one (docker run -d): one the run stopped starts again at its turn
        ABHelper::backupLog(ABHelper::dump("rebuild_container $dependent: $exit, output", $output), ABHelper::LOGLEVEL_DEBUG);
        $dockerClient->flushCaches();
        if ($old !== null) {
            self::$recreated[$old] = $dependent; // the ones on its network point at its old Id, if it changed
        }
        $now = self::inspect($dependent);
        if ($now === null) {
            ABHelper::backupLog("Rebuilding '$dependent' removed it and could not create it again: add it on the Docker tab (Add Container, then '$dependent' under User templates)" . self::thenRebuild($behind, ' from there') . '.', ABHelper::LOGLEVEL_ERR);
            return false;
        }
        if ($now === false) { // one that ran before may be left stopped by the script: only an error is sent under "Errors only"
            ABHelper::backupLog("Could not check whether rebuilding '$dependent' worked, as Docker could not be read: if it is stopped, start it from the Docker tab; if it cannot connect, $how$then.", $run ? ABHelper::LOGLEVEL_ERR : ABHelper::LOGLEVEL_WARN);
            return !$run; // held: the run's own start shows Docker's answer
        }
        $id = self::target((string)($now['HostConfig']['NetworkMode'] ?? ''));
        if ($id !== $target['Id']) { // the script reports nothing, only the result shows
            ABHelper::backupLog("Could not rebuild '$dependent'. $fix", ABHelper::LOGLEVEL_ERR);
            return false;
        }
        ABHelper::backupLog("Rebuilt '$dependent' from its Unraid template: this run recreated '$network', whose network it used."); // the template sets its network, as for the Docker tab's rebuild
        return self::matchState($dependent, $run, $now, $behind);
    }

    /** Before rebuild() runs the script: $network's container as Docker's inspect shows it now; when $dependent cannot be rebuilt, what rebuild() returns, after the log line ($fix, $advice, $behind: rebuild()'s) */
    private static function ready(string $dependent, string $network, bool $run, string $fix, string $advice, array $behind): array|bool {
        $xml   = self::template($dependent);
        $wants = $xml instanceof \SimpleXMLElement ? self::network($xml) : $xml;
        if ($wants === null) { // rebuild_container would not recreate it the way it was made
            ABHelper::backupLog("Could not rebuild '$dependent'. $fix", ABHelper::LOGLEVEL_ERR);
            return false;
        }
        if (!file_exists(self::REBUILD)) {
            ABHelper::backupLog("Could not rebuild '$dependent': this Unraid has no rebuild_container script (6.12.4 and later have it). $fix", self::$noScriptSaid ? ABHelper::LOGLEVEL_INFO : ABHelper::LOGLEVEL_ERR);
            self::$noScriptSaid = true;
            return false;
        }
        $target = $wants === false ? false : self::inspect($network); // the script removes $dependent first: on a missing network container it is not created again
        if (!is_array($target)) {
            $why = $target === null ? "'$network', whose network it uses, no longer exists. Once '$network' is back, $advice." : "Docker could not be read to check it against '$network', whose network it uses. If '$dependent' cannot start or reach anything, $advice.";
            ABHelper::backupLog("Did not rebuild '$dependent': $why", $target === null ? ABHelper::LOGLEVEL_ERR : ABHelper::LOGLEVEL_WARN);
            return $target === false && !$run; // held: the run's own start shows Docker's answer
        }
        if ($wants !== $network) { // the script could recreate it on another network, and start it there if it is in autostart
            ABHelper::backupLog("Did not rebuild '$dependent': the run cannot confirm that its Unraid template puts it on the network of '$network', which it uses now. " . self::networkAdvice($dependent, $network) . self::thenRebuild($behind) . '.', ABHelper::LOGLEVEL_ERR);
            return false;
        }
        if (!self::sameImage($dependent, $xml)) { // the script runs the template's image name: a newer pull of it, or none (Docker pulls it), would update it
            ABHelper::backupLog("Did not rebuild '$dependent': the run cannot confirm that a rebuild from its Unraid template (image '" . (string)$xml->Repository . "') would run the image it runs now. $fix", ABHelper::LOGLEVEL_ERR);
            return false;
        }
        return $target;
    }

    /** After $dependent's rebuild ($now: Docker's inspect): started if it ran before ($run) and the script left it stopped (not in autostart), else stopped, if the script started it, for the run's own start; false when that start failed, so $behind, on its old Id, is not rebuilt yet */
    private static function matchState(string $dependent, bool $run, array $now, array $behind): bool {
        global $dockerClient;
        if ($run !== !empty($now['State']['Running'])) {
            $code = $run ? $dockerClient->startContainer($dependent) : $dockerClient->stopContainer($dependent); // stopped: the run's start would find it running
            if ($code !== true && $run) {
                ABHelper::backupLog("'$dependent' was rebuilt but did not start: " . (self::startFailure($dependent, (string)$code) ?? "Code: $code.") . ' Start it from the Docker tab' . self::thenRebuild($behind) . '.', ABHelper::LOGLEVEL_ERR);
                return false;
            }
            if ($code !== true) {
                ABHelper::backupLog("'$dependent' was rebuilt, but stopping it again for the run's own start failed (Code: $code): that start finds it running.", ABHelper::LOGLEVEL_WARN);
            }
        }
        if ($run) {
            self::waitDelay($dependent);
        }
        return true;
    }

    /** What moves $name onto its network container's new Id: Unraid's rebuild from its template, else whatever made it */
    private static function rebuildHow(string $name): string {
        return self::template($name) !== null ? "rebuild '$name' from the Docker tab" : "recreate '$name' the way it was made, as it has no usable Unraid template";
    }

    /** The Unraid template rebuild_container would read for $name (Unraid 7 ties one only to the dockerman label xmlToCommand sets); null when it has none, or the one Unraid finds names another; false when Docker could not be read */
    private static function template(string $name): \SimpleXMLElement|false|null {
        $ct = self::inspect($name);
        if (!is_array($ct)) {
            return false;
        }
        $file = ($ct['Config']['Labels']['net.unraid.docker.managed'] ?? null) === 'dockerman' ? (new \DockerTemplates())->getUserTemplate($name) : false;
        $xml  = $file ? @simplexml_load_file($file) : false;
        return $xml !== false && (string)$xml->Name === $name ? $xml : null; // getUserTemplate matches with ==, so '01' can find the one of '001'
    }

    /** The container whose network $xml puts its container on (Extra Parameters' --net first, as xmlToCommand), '' for none */
    private static function network(\SimpleXMLElement $xml): string {
        return self::target(self::extraNetwork((string)$xml->ExtraParams) ?? self::networkField($xml)) ?? '';
    }

    /** Whether a rebuild from $xml runs the image $name runs now: false too when Docker could not be read, has no image by that name, or would pull first */
    private static function sameImage(string $name, \SimpleXMLElement $xml): bool {
        global $dockerClient;
        $now  = self::inspect($name);
        $repo = (string)$xml->Repository;
        if (preg_match('/--pull(?:=|\s+)always/', str_replace(['\\', '"', "'"], '', (string)$xml->ExtraParams))) { // quotes and escapes do not change what Docker reads
            return false; // Docker pulls before it creates: a newer image would run
        }
        if (str_contains($repo, '@')) { // a digest names one image for good: the same one when it made the container
            return is_array($now) && ($now['Config']['Image'] ?? null) === $repo;
        }
        $id = $dockerClient->getImageID(preg_match('~:[^/]*$~', $repo) ? $repo : "$repo:latest"); // Docker's implicit tag: getImageID adds none after a registry's port
        return is_array($now) && !empty($id) && str_starts_with(str_replace('sha256:', '', (string)($now['Image'] ?? '')), $id);
    }

    /** The Network field (or the older Networking/Mode, when it is empty) as Unraid 7.0 and later read it, which pass a container: value to Docker as written; '' on 6.12 and when the version is unread */
    private static function networkField(\SimpleXMLElement $xml): string {
        if (!self::fieldCounts()) {
            return ''; // 6.12's xmlToVar passes a value that names no Docker network, container: too, as none
        }
        $field = (string)$xml->Network;
        if ($field === '' && isset($xml->Networking->Mode)) { // as xmlToVar: templates that omit <Network> keep the older element
            $field = (string)$xml->Networking->Mode;
        }
        return $field;
    }

    /** True when this Unraid (7.0 and later) passes a container: Network field to Docker; false on 6.12 and when the version is unread */
    private static function fieldCounts(): bool {
        global $unraidVersion;
        $version = $unraidVersion['version'] ?? '';
        return $version !== '' && version_compare($version, '7.0.0', '>=');
    }

    /** How to put $dependent on $network's network in its template, in the terms of this Unraid's edit page */
    private static function networkAdvice(string $dependent, string $network): string {
        return self::fieldCounts()
            ? "To keep it on that network, edit '$dependent' on the Docker tab: set Network Type to Container and Container Network to '$network', remove any --net or --network from its Extra Parameters, and apply"
            : "To keep it on that network, edit '$dependent' on the Docker tab: put --net=container:$network in its Extra Parameters, with no other --net or --network there, and apply";
    }

    /** The network one plain --net= or --network= in Extra Parameters sets (Unraid then leaves out the Network field); null when no --net or --network followed by =, a space or the end appears in them, quoted or not; '' when the run cannot tell (quoted, spaced, several, only inside a value, or after an option that may take it as its value) */
    private static function extraNetwork(string $extra): ?string {
        if (!preg_match('/--net(?:work)?(?:=|\s|$)/', $extra)) { // Unraid before 7.2.6 finds --net= anywhere, inside quotes too, and then leaves out the Network field
            return null;
        }
        preg_match_all('/(?:[^\s\'"\\\\]+|\\\\.|\'[^\']*\'|"(?:[^"\\\\]|\\\\.)*")+/', $extra, $words); // shell words: a --net inside quotes is a value
        $flags = preg_grep('/^--net(?:work)?(?:=|$)/', $words[0]);
        $at    = count($flags) === 1 ? array_key_first($flags) : null;
        if ($at === null || self::takesNext($words[0][$at - 1] ?? '')) { // --env --net=x: Docker reads the flag as --env's value
            return '';
        }
        return preg_match('/^--net(?:work)?=([^\s\'"\\\\]+)$/', $flags[$at], $m) ? $m[1] : '';
    }

    /** Whether Docker reads the word after $word as its value: an option written without = that is not one of SWITCHES (or a cluster of their short forms) */
    private static function takesNext(string $word): bool {
        $word = str_replace(['\'', '"', '\\'], '', $word); // quotes and escapes do not change which option Docker reads
        if (!str_starts_with($word, '-') || str_contains($word, '=')) {
            return false;
        }
        return str_starts_with($word, '--') ? !in_array($word, self::SWITCHES, true) : !preg_match('/^-[diPqt]+$/', $word);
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
        self::waitDelay($dependent);
        return true;
    }

    /** $name's autostart delay, as after the run's own starts */
    private static function waitDelay(string $name): void {
        if ($delay = ABHelper::autostartDelay($name)) {
            ABHelper::backupLog("'$name' has a delay set, waiting $delay seconds before carrying on");
            sleep($delay);
        }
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
