<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABHelper.php';

/** What a run does for Docker Compose stacks, read from the labels Compose puts on its containers: the start order depends_on asks for, and the groups that keep stacks together */
class ABCompose {

    private const LABEL = 'com.docker.compose.';

    /** Container => the containers it depends on. Empty until load(): the pages, and a run with the setting off, keep their order */
    private static array $dependsOn = [];

    /** Container => the group that keeps its stack together for this run (stacks()); empty as $dependsOn is */
    private static array $stackOf = [];

    /** The links inOrder() could not follow, as text => true, for logOrder() */
    private static array $loops = [];

    /** Reads the run's stacks and every container's depends_on, of the ones outside the run too: they can link two inside it. False when there is nothing to do, which it logs */
    public static function load(): bool {
        global $abSettings;
        $containers = ABSettings::dockerLabels();
        if ($containers === null) {
            ABHelper::backupLog("Docker's container list could not be read, so Keep Compose stacks together? has no effect on this run: the container order stays as it is.", ABHelper::LOGLEVEL_WARN);
            return false;
        }
        $containers      = array_filter($containers, [self::class, 'made']);
        self::$dependsOn = self::links($containers);
        $oneByOne        = $abSettings->backupMethod === 'oneAfterTheOther'; // with Stop all, the order alone is enough
        self::$stackOf   = $oneByOne ? self::stacks(array_map(fn($labels) => $labels[self::LABEL . 'project'] ?? '', $containers)) : [];
        if (!self::$dependsOn && !self::$stackOf) {
            ABHelper::backupLog("Keep Compose stacks together? is Yes, but Docker has no container whose depends_on names another one" . ($oneByOne ? ", and this run has no stack to group" : '') . ", so the container order stays as it is.");
        }
        return self::$dependsOn || self::$stackOf;
    }

    /** Whether Compose made the container with $labels. Its project and service do not tell: docker compose build writes both into an image, for whatever runs it */
    public static function made(array $labels): bool {
        return isset($labels[self::LABEL . 'container-number']);
    }

    /** Every container's depends_on as container => the containers it starts after, read from $containers' labels */
    private static function links(array $containers): array {
        global $allContainers;
        $services = [];
        foreach ($containers as $name => $labels) {
            if (isset($labels[self::LABEL . 'service'])) {
                $services[$labels[self::LABEL . 'project'] ?? ''][$labels[self::LABEL . 'service']][] = (string)$name; // a scaled service has several
            }
        }
        $networks  = array_map([ABNetDeps::class, 'networkMode'], array_column($allContainers, null, 'Name'));
        $dependsOn = [];
        foreach ($containers as $name => $labels) {
            $stack = $services[$labels[self::LABEL . 'project'] ?? ''] ?? [];
            foreach (explode(',', $labels[self::LABEL . 'depends_on'] ?? '') as $entry) {
                foreach ($stack[explode(':', $entry)[0]] ?? [] as $needed) { // service:condition:restart; older Compose leaves out the last one or two
                    // $needed itself only starts after the container whose network it uses, and so on down the chain: ABNetDeps::holdStart()
                    for ($on = $needed; $on !== null && !in_array($on, $dependsOn[$name] ?? [], true); $on = $networks[$on] ?? null) {
                        $dependsOn[$name][] = $on;
                    }
                }
            }
        }
        return $dependsOn;
    }

    /**
     * The run's containers as container => group: one group for each stack it backs up two or more of. A stack with a container in a group set by hand stays as it was set
     * @param array $projectOf container => its Compose project, '' for none
     */
    private static function stacks(array $projectOf): array {
        global $dockerContainers, $abSettings;
        $stacks = [];
        foreach (array_column($dockerContainers, 'Name') as $name) {
            $settings = $abSettings->getContainerSpecificSettings($name);
            if (($projectOf[$name] ?? '') !== '' && $settings['skip'] !== 'yes') {
                $stacks[$projectOf[$name]][$name] = $settings['group'];
            }
        }
        $stackOf = [];
        foreach ($stacks as $project => $groups) {
            $byHand = array_filter($groups, fn($group) => $group !== '');
            if (!$byHand && count($groups) > 1) {
                $stackOf += array_fill_keys(array_keys($groups), "$project (Compose)"); // no typed group has this name: groupName() keeps word characters only
            } elseif ($byHand && count(array_unique($groups)) > 1) {
                ABHelper::backupLog("The Compose stack '$project' is not kept together, because '" . key($byHand) . "' is in the group '" . current($byHand) . "'. Put the whole stack in one group, or none of it.");
            }
        }
        return $stackOf;
    }

    /** The group that keeps $name's stack together for this run, '' for none */
    public static function stackOf(string $name): string {
        return self::$stackOf[$name] ?? '';
    }

    /** Whether $group is one that stacks() made, so no saved order names it */
    public static function isStack(string $group): bool {
        return in_array($group, self::$stackOf, true);
    }

    /**
     * Moves each container or group up to just before the first one that depends on it; the rest keep their places
     * @param array $sorted sortContainers' list, in start order
     * @param array $groupOf container => its group, for those $sorted lists as a group: a group moves as one
     */
    public static function inOrder(array $sorted, array $groupOf): array {
        global $abSettings;
        if (!self::$dependsOn) {
            return $sorted;
        }
        $units = [];
        foreach ($sorted as $ct) {
            $units[($ct['isGroup'] ? '__grp__' : '') . $ct['Name']] = $ct;
        }
        // The run leaves a skipped member alone, so what it depends on does not hold its group back
        $groupOf = array_filter($groupOf, fn($name) => $abSettings->getContainerSpecificSettings((string)$name)['skip'] !== 'yes', ARRAY_FILTER_USE_KEY);
        $groupOf = array_map(fn($group) => "__grp__$group", $groupOf);
        $ordered = $done = [];
        $visit   = function (string $unit, string $from = '') use (&$visit, &$ordered, &$done, $units, $groupOf) {
            $done[$unit] = false; // begun
            $from        = isset($units[$unit]) ? $unit : $from; // the last one of the run on the way here
            $needs       = self::needs($unit, $groupOf);
            foreach (array_keys(array_intersect_key($units, $needs) + $needs) as $needed) { // in $sorted's order; one outside the run is only passed through
                if (!isset($done[$needed])) {
                    $visit((string)$needed, $from);
                } elseif (!$done[$needed] && (string)$needed !== $from) { // back to $from itself, through one outside the run: nothing to order
                    self::$loops[self::label($unit) . ' to ' . self::label((string)$needed)] = true;
                }
            }
            $done[$unit] = true;
            if (isset($units[$unit])) {
                $ordered[] = $units[$unit];
            }
        };
        foreach (array_keys($units) as $unit) {
            if (!isset($done[$unit])) {
                $visit((string)$unit);
            }
        }
        return $ordered;
    }

    /** What $unit of inOrder() depends on, as unit => true; a group's is what its members do */
    private static function needs(string $unit, array $groupOf): array {
        $needs = [];
        foreach (array_keys($groupOf, $unit, true) ?: [$unit] as $name) {
            foreach (self::$dependsOn[$name] ?? [] as $needed) {
                $needs[$groupOf[$needed] ?? $needed] = true;
            }
        }
        unset($needs[$unit]); // members of one group: groupMembers() sorts those
        return $needs;
    }

    /**
     * Logs the order the run uses, each group with its members, and the links it does not follow. Compose refuses a loop, so one comes from a group
     * with part of a stack, or from old labels: Compose does not recreate a container for a changed depends_on
     */
    public static function logOrder(array $sorted): void {
        global $abSettings;
        $names = array_map(fn($ct) => $ct['isGroup'] ? "group '{$ct['Name']}' (" . implode(', ', array_column(ABHelper::groupMembers($ct['Name']), 'Name')) . ')' : $ct['Name'], $sorted);
        if (self::$loops) {
            ABHelper::backupLog("Compose depends_on is not followed from " . implode(', from ', array_keys(self::$loops)) . ": each would have to start before the other. Put the whole stack in one group, or none of it; if it already is, recreate its containers so their labels match the Compose file.", ABHelper::LOGLEVEL_WARN);
        }
        $how = "containers start again in this order, one on another container's network after that one"; // ABNetDeps::holdStart()
        $how = $abSettings->backupMethod === 'oneAfterTheOther' ? "one at a time, from the last to the first, a group as one: its $how" : "$how; they stop in reverse";
        ABHelper::backupLog("Container order, with Keep Compose stacks together? on Yes ($how): " . implode(', ', $names));
    }

    /** How the log names a unit of inOrder() */
    private static function label(string $unit): string {
        return str_starts_with($unit, '__grp__') ? "group '" . substr($unit, strlen('__grp__')) . "'" : "'$unit'";
    }
}
