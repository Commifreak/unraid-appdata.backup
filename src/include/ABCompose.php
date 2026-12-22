<?php

namespace unraid\plugins\AppdataBackup;

require_once __DIR__ . '/ABHelper.php';

/** The start order Docker Compose's depends_on asks for, read from the labels Compose puts on its containers */
class ABCompose {

    private const LABEL = 'com.docker.compose.';

    /** Container => the containers it depends on. Empty until load(): the pages, and a run with the setting off, keep their order */
    private static array $dependsOn = [];

    /** Links already logged as not followed: a run sorts several times */
    private static array $said = [];

    /** Reads every container's depends_on, of the ones outside the run too: they can link two inside it. False when there is none to follow, which it logs */
    public static function load(): bool {
        $containers = ABSettings::dockerLabels();
        if ($containers === null) {
            ABHelper::backupLog("Docker's container list could not be read, so this run does not follow Compose depends_on.", ABHelper::LOGLEVEL_WARN);
            return false;
        }
        $services = [];
        foreach ($containers as $name => $labels) {
            $services[$labels[self::LABEL . 'project'] ?? ''][$labels[self::LABEL . 'service'] ?? ''][] = (string)$name; // a scaled service has several
        }
        self::$dependsOn = [];
        foreach ($containers as $name => $labels) {
            $project = $labels[self::LABEL . 'project'] ?? '';
            foreach ($project === '' ? [] : explode(',', $labels[self::LABEL . 'depends_on'] ?? '') as $entry) {
                $service = explode(':', $entry)[0]; // service:condition:restart; older Compose leaves out the last one or two
                foreach ($service === '' ? [] : $services[$project][$service] ?? [] as $needed) {
                    self::$dependsOn[$name][] = $needed;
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
        $ordered = $done = $loops = [];
        $visit   = function (string $unit) use (&$visit, &$ordered, &$done, &$loops, $units, $groupOf) {
            $done[$unit] = false; // begun
            $needs       = self::needs($unit, $groupOf);
            foreach (array_keys(array_intersect_key($units, $needs) + $needs) as $needed) { // in $sorted's order; one outside the run is only passed through
                if (!isset($done[$needed])) {
                    $visit((string)$needed);
                } elseif (!$done[$needed]) {
                    $loops[] = self::label($unit) . ' to ' . self::label((string)$needed);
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
        self::reportLoops($loops);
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

    /** Logs the order the run uses, each group with its members */
    public static function logOrder(array $sorted): void {
        global $abSettings;
        $names = array_map(fn($ct) => $ct['isGroup'] ? "group '{$ct['Name']}' (" . implode(', ', array_column(ABHelper::groupMembers($ct['Name']), 'Name')) . ')' : $ct['Name'], $sorted);
        $how   = $abSettings->backupMethod === 'oneAfterTheOther' ? 'one at a time, from the last to the first; inside a group they start in this order' : 'they start in this order and stop in reverse';
        ABHelper::backupLog("Container order, following Compose depends_on ($how): " . implode(', ', $names));
    }

    /** Compose refuses a loop, so it comes from a group with part of a stack, or from old labels: Compose does not recreate a container for a changed depends_on */
    private static function reportLoops(array $loops): void {
        if ($new = array_diff($loops, self::$said)) {
            self::$said = [...self::$said, ...$new];
            ABHelper::backupLog("Compose depends_on is not followed from " . implode(', from ', $new) . ": each would have to start before the other. Put the whole stack in one group, or none of it; if it is in no group, recreate its containers so their labels match the Compose file.", ABHelper::LOGLEVEL_WARN);
        }
    }

    /** How the log names a unit of inOrder() */
    private static function label(string $unit): string {
        return str_starts_with($unit, '__grp__') ? "group '" . substr($unit, strlen('__grp__')) . "'" : "'$unit'";
    }
}
