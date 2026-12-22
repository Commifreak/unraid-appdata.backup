<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABHelper.php';

/** The start order Docker Compose's depends_on asks for, read from the labels Compose puts on its containers */
class ABCompose {

    private const LABEL = 'com.docker.compose.';

    /** Container => the containers it depends on. Empty until load(): the pages, and a run with the setting off, keep their order */
    private static array $dependsOn = [];

    /** The links inOrder() could not follow, as text => true, for logOrder() */
    private static array $loops = [];

    /** Reads every container's depends_on, of the ones outside the run too: they can link two inside it. False when there is none to follow, which it logs */
    public static function load(): bool {
        global $allContainers;
        $containers = ABSettings::dockerLabels();
        if ($containers === null) {
            ABHelper::backupLog("Docker's container list could not be read, so this run does not follow Compose depends_on.", ABHelper::LOGLEVEL_WARN);
            return false;
        }
        $services = [];
        foreach ($containers as $name => $labels) {
            if (isset($labels[self::LABEL . 'service'])) {
                $services[$labels[self::LABEL . 'project'] ?? ''][$labels[self::LABEL . 'service']][] = (string)$name; // a scaled service has several
            }
        }
        $networks        = array_map([ABNetDeps::class, 'networkMode'], array_column($allContainers, null, 'Name'));
        self::$dependsOn = [];
        foreach ($containers as $name => $labels) {
            $stack = $services[$labels[self::LABEL . 'project'] ?? ''] ?? [];
            foreach (explode(',', $labels[self::LABEL . 'depends_on'] ?? '') as $entry) {
                foreach ($stack[explode(':', $entry)[0]] ?? [] as $needed) { // service:condition:restart; older Compose leaves out the last one or two
                    // $needed itself only starts after the container whose network it uses, and so on down the chain: ABNetDeps::holdStart()
                    for ($on = $needed; $on !== null && !in_array($on, self::$dependsOn[$name] ?? [], true); $on = $networks[$on] ?? null) {
                        self::$dependsOn[$name][] = $on;
                    }
                }
            }
        }
        if (!self::$dependsOn) {
            ABHelper::backupLog("Follow Compose depends_on? is Yes, but Docker has no container whose depends_on names another one, so the container order stays as it is.");
        }
        return (bool)self::$dependsOn;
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
        $how = $abSettings->backupMethod === 'oneAfterTheOther' ? "one at a time, from the last to the first; inside a group, $how" : "$how; they stop in reverse";
        ABHelper::backupLog("Container order, following Compose depends_on ($how): " . implode(', ', $names));
    }

    /** How the log names a unit of inOrder() */
    private static function label(string $unit): string {
        return str_starts_with($unit, '__grp__') ? "group '" . substr($unit, strlen('__grp__')) . "'" : "'$unit'";
    }
}
