<?php

namespace unraid\plugins\AppdataBackup;

/** What a container's Unraid template says: the template rebuild_container reads, the network and image it gives, and how to edit its network on this Unraid */
class ABTemplate {

    /** docker run's on/off switches (29.9 --help): any other option written without = takes the next word as its value */
    private const SWITCHES = ['--detach', '--help', '--init', '--interactive', '--no-healthcheck', '--oom-kill-disable', '--privileged', '--publish-all', '--quiet', '--read-only', '--rm', '--sig-proxy', '--tty', '--use-api-socket'];

    /** The Unraid template rebuild_container would read for $name (Unraid 7 ties one only to the dockerman label xmlToCommand sets); null when it has none, or the one Unraid finds names another; false when Docker could not be read */
    public static function template(string $name): \SimpleXMLElement|false|null {
        $ct = ABHelper::inspect($name);
        if (!is_array($ct)) {
            return false;
        }
        $file = ($ct['Config']['Labels']['net.unraid.docker.managed'] ?? null) === 'dockerman' ? (new \DockerTemplates())->getUserTemplate($name) : false;
        $xml  = $file ? @simplexml_load_file($file) : false;
        return $xml !== false && (string)$xml->Name === $name ? $xml : null; // getUserTemplate matches with ==, so '01' can find the one of '001'
    }

    /** Whether update_container cannot update $name: made another way, or its template is gone; null when Docker could not be read. Without Unraid's label, which 6.10 began to set, the template tells */
    public static function madeElsewhere(string $name): ?bool {
        $ct = ABHelper::inspect($name);
        if (!$ct) {
            return $ct === null ? false : null; // null from inspect: Docker no longer has it
        }
        $labels = $ct['Config']['Labels'] ?? [];
        return ABCompose::made($labels) || ($labels['net.unraid.docker.managed'] ?? 'dockerman') !== 'dockerman' || !(new \DockerTemplates())->getUserTemplate($name);
    }

    /** The network mode that decides whether $xml puts its container on another container's network: Extra Parameters' --net (first, as xmlToCommand), else the Network field on Unraid 7.0 and later; '' for neither, or when the run cannot tell */
    public static function containerNetworkMode(\SimpleXMLElement $xml): string {
        return self::extraNetwork((string)$xml->ExtraParams) ?? self::networkField($xml);
    }

    /** Whether a rebuild from $xml runs the image $name runs now: false too when Docker could not be read, has no image by that name, or would pull first */
    public static function sameImage(string $name, \SimpleXMLElement $xml): bool {
        global $dockerClient;
        $now  = ABHelper::inspect($name);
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
    public static function networkAdvice(string $dependent, string $network): string {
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
}
