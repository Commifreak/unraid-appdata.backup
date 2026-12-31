<?php
$beta = '';
if (str_contains($_SERVER['REQUEST_URI'], 'Beta')) {
    $beta = '.beta';
}

require_once("/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php");
require_once("/usr/local/emhttp/plugins/appdata.backup$beta/include/ABSettings.php");
require_once("/usr/local/emhttp/plugins/appdata.backup$beta/include/ABHelper.php");

use unraid\plugins\AppdataBackup\ABCron;
use unraid\plugins\AppdataBackup\ABHelper;
use unraid\plugins\AppdataBackup\ABSettings;

require_once __DIR__ . '/retention.php';

if (!ABHelper::isArrayOnline()) {
    echo "<h1>Oooopsie!</h1><p>The array is NOT online!</p>";
    return;
}


/**
 * POST Handling
 */
if (isset($_POST['extraScheduleForm'])) {
    $abExtraNotSaved = ABSettings::storeForm($_POST); // read by extra.php
} elseif ($_POST) {
    if (isset($_POST['debugForm'])) {
        echo "<pre>" . print_r($_POST, true) . "</pre>";
        exit;
    }
    if (!file_exists(ABSettings::$pluginDir)) {
        mkdir(ABSettings::$pluginDir);
    }

    if (isset($_POST['migrateConfig'])) {
        $abSettings = ABSettings::savedConfig();
        if ($abSettings === false) {
            echo "<h1>Not migrated!</h1><p>config.json on the flash drive could not be read, so migrating would have lost the settings kept in it. Check the flash drive, then migrate again.</p>";
            exit;
        }
        if ($abSettings !== null) {
            new ABSettings(); // names every setting it cannot read: a defaults or container row of the wrong type would stop the writes below
            if (ABSettings::$unreadable) {
                echo '<h1>Not migrated!</h1><p>' . htmlspecialchars(ABSettings::unreadableWarning()) . ' Then migrate again.</p>';
                exit;
            }
        }
        $abSettings ??= []; // not settings: the migration replaces it, as the Settings tab's Save does
        $oldConfig = json_decode(file_get_contents('/boot/config/plugins/ca.backup2/BackupOptions.json'), true);

        if (!empty($oldConfig['destinationShare'])) {
            $abSettings['destination'] = $oldConfig['destinationShare'];
        }

        $abSettings['allowedSources'] = ['/mnt/user/appdata', '/mnt/cache/appdata'];

        if (!empty($oldConfig['source']) && !in_array(rtrim($oldConfig['source'], '/'), $abSettings['allowedSources'])) {
            $abSettings['allowedSources'][] = rtrim($oldConfig['source'], '/');
        }
        $abSettings['allowedSources'] = implode("\r\n", $abSettings['allowedSources']); // Hackety hack! 😅 ABSettings parses this setting as text

        if (!empty($oldConfig['compression'])) {
            $abSettings['compression'] = $oldConfig['compression'] == 'yes' ? 'yes' : 'no';
        }
        if (!empty($oldConfig['verify'])) {
            $abSettings['defaults']['verifyBackup'] = $oldConfig['verify'] == 'yes' ? 'yes' : 'no';
        }
        if (!empty($oldConfig['usbDestination'])) {
            $abSettings['flashBackup'] = 'yes';
        } else {
            $abSettings['flashBackup'] = 'no';
        }
        if (!empty($oldConfig['xmlDestination'])) {
            $abSettings['backupVMMeta'] = 'yes';
        } else {
            $abSettings['backupVMMeta'] = 'no';
        }

        if (!empty($oldConfig['stopScript'])) {
            $abSettings['preRunScript'] = $oldConfig['stopScript']; // Yes, the postScript is executed as custom stop script at the beginning!
        }
        if (!empty($oldConfig['preStartScript'])) {
            $abSettings['postBackupScript'] = $oldConfig['preStartScript']; // preStart is right before docker starts.
        }
        if (!empty($oldConfig['startScript'])) {
            $abSettings['postRunScript'] = $oldConfig['startScript']; // start was executed after all actions are done
        }


        if (!empty($oldConfig['updateApps'])) {
            $abSettings['defaults']['updateContainer'] = $oldConfig['updateApps'] == 'yes' ? 'yes' : 'no';
        }
        if (!empty($oldConfig['deleteOldBackup'])) {
            $abSettings['deleteBackupsOlderThan'] = $oldConfig['deleteOldBackup'];
        }

        $abSettings['backupFrequency']           = $oldConfig['cronSetting'];
        $abSettings['backupFrequencyWeekday']    = $oldConfig['cronDay'];
        $abSettings['backupFrequencyDayOfMonth'] = $oldConfig['cronMonth'];
        $abSettings['backupFrequencyHour']       = $oldConfig['cronHour'];
        $abSettings['backupFrequencyMinute']     = $oldConfig['cronMinute'];
        $abSettings['backupFrequencyCustom']     = $oldConfig['cronCustom'];

        if (!empty($oldConfig['dontStop'])) {
            foreach ($oldConfig['dontStop'] as $container => $true) {
                $abSettings['containerSettings'][$container]['skip'] = 'yes';
            }
        }

        if (!ABSettings::store($abSettings)) {
            echo "<h1>Not migrated!</h1><p>config.json on the flash drive could not be written. Check the flash drive, then migrate again.</p>";
            exit;
        }
        // This branch exits, so the ABCron::write() call after a normal save never runs for it
        [$code, $out] = ABCron::write(new ABSettings());
        if ($code != 0) {
            echo "<h1>Cron error!</h1><p>" . htmlspecialchars(implode('; ', $out)) . "</p>";
            exit; // no success message or reload, so the error stays on screen
        }

        echo "<h1 style='color: green'>Settings were migrated!</h1><p>Please wait...</p><hr />";
        echo "<script>
window.setTimeout(function() {
    window.location=window.location.href;
}, 5000);
</script>";
        exit;
    }

    //Hack the order string
    parse_str($_POST['containerOrder'], $containerOrder);
    if (empty($containerOrder)) {
        $_POST['containerOrder'] = [];
    } else {
        $_POST = array_merge($_POST, $containerOrder);
    }

    if (!empty($_POST['containerGroupOrder'])) {
        foreach ($_POST['containerGroupOrder'] as $group => $order) {
            $containerOrder = null;
            parse_str($order, $containerOrder);
            if (empty($containerOrder)) {
                unset($_POST['containerGroupOrder'][$group]); # delete group from config
            } else {
                $_POST['containerGroupOrder'][$group] = $containerOrder['containerGroupOrder'][$group];
            }
        }
    }

    // Unraid draws the tabs before this runs, so the Extra schedule tab only follows the toggle on the next load
    $abExtraWas    = json_decode((string)@file_get_contents(ABSettings::getConfigPath()), true)['extraSchedule'] ?? 'no';
    $abNotSaved    = ABSettings::storeForm($_POST);
    $abTabsChanged = $abNotSaved === null && $abExtraWas !== ($_POST['extraSchedule'] ?? 'no'); // a refused Save changed nothing, and the reload would hide why
}

$abSettings = new ABSettings();

if ($_POST) {
    list($code, $out) = ABCron::write($abSettings);
}


/**
 * Please stop using global variables 🤐
 */
if (strstr('white,azure', $display['theme'])) {
    $bgcolor = '#f2f2f2';
} else {
    $bgcolor      = '#1c1c1c';
    $selectBorder = '1px solid #1c1b1b';
}

?>
<link type="text/css" rel="stylesheet" href="<?php autov('/webGui/styles/jquery.filetree.css') ?>">
<?php include_once __DIR__ . '/head.php'; ?>
<style>
    .fileTree {
        background: <?=$bgcolor?>;
        width: 300px;
        max-height: 150px;
        overflow-y: scroll;
        overflow-x: hidden;
        position: absolute;
        z-index: 100;
        display: none
    }

    blockquote select, blockquote textarea {
        color: black;
    }

    blockquote textarea:focus {
        background-color: unset;
    }

    <?php if(isset($selectBorder)): ?>
    blockquote select, blockquote textarea, blockquote input[type="text"] {
        border-bottom: <?= $selectBorder ?>;
        color: <?= $bgcolor ?>;
    }

    <?php endif; ?>

    .dockerSettings dt {
        width: 54%;
    }

    .sortable {
        list-style-type: none;
    }

    .sortable li {
        margin: 0 15px 15px 15px;
    }

    .sortable .ab-drag {
        cursor: n-resize;
    }

    .caBackupMigrationDiv {
        border: 1px solid red;
        border-radius: 25px;
        background: rgba(250, 33, 0, 0.3);
        padding: 0 10px 10px 10px;
    }

</style>

<div class="title"><span class="left"><i class="fa fa-hand-peace-o title"></i>Welcome to appdata backup</span></div>
<p>Welcome to the appdata backup plugin!</p>
<p>This plugin allows you to back up and restore all your appdata content! It takes care of everything (stop/start
    docker containers) including some extras (update docker containers)</p>
<p><b>For first time setup</b>, you need to know how this plugin works! The main options are the <code>Appdata
        sources</code> and the <code>Backup destination</code>. The latter should be self-explanatory.<br/>The plugin
    does not simply copy the contents of <code>appdata</code> anymore (like the previous plugin did). It reads all docker
    containers' mapped volumes. And this file/folder list will be the list we work with.</p>
<p>It also distinguishes between internal and external volumes/mappings. And here the <code>Appdata sources</code> come into
    play. Every volume mapping within those paths is considered "internal". Like "for the container to work"-internal
    (configs, logs etc.).<br/>Any mapping outside those paths is "external". Like storage or something (cloud, plex,
    ...).</p>
<p>In the default configuration, the plugin only backs up internal mappings and skips external ones. You can
    adjust that for every container.</p>
<p>Please also read the help block for <b>Appdata sources</b> by clicking the title of the option!</p>

<div class="title"><span class="left"><i class="fa fa-cog title"></i>Main settings</span></div>

<?php
if (file_exists('/boot/config/plugins/ca.backup2/BackupOptions.json')) {
    echo <<<HTML
<div class="caBackupMigrationDiv">
<h3>Found configuration from old CA.Backup2 plugin!</h3>
<p>Do you want to migrate your existing settings herein? <small>This message will be displayed as long as the old config is found. Remove the plugin to get rid of this message.</small></p>
</div>
<form action="" method="post">
<input type="hidden" name="migrateConfig" value="" />
<button>Migrate settings</button>
</form>
<hr />
HTML;

}

if (($abNotSaved ?? null) === ABSettings::NOT_WRITTEN) {
    echo '<p class="ab-warn">' . ABSettings::NOT_WRITTEN_TEXT . '</p>';
}
if (($abNotSaved ?? null) === ABSettings::NOT_READ) {
    echo '<p class="ab-warn">Not saved: config.json on the flash drive could not be read, so saving would have lost the settings kept in it, such as the Extra schedule tab\'s. Check the flash drive, then Save again.</p>';
}
if (($abUnreadable = ABSettings::unreadableWarning()) !== '') {
    echo '<p class="ab-warn">' . htmlspecialchars($abUnreadable) . '</p>';
}
if (($abBadCron = ABCron::warning()) !== '') {
    echo '<p class="ab-warn">' . htmlspecialchars($abBadCron) . '</p>';
}
if (ABSettings::$skipKeptWhy !== null) {
    echo '<p class="ab-warn">Skip new containers? was not changed: ' . htmlspecialchars(ABSettings::$skipKeptWhy) . ', so the containers already there could not keep their Skip?. Set it again and Save once the Docker tab lists your containers.'
        . (empty($abTabsChanged) ? '' : ' <a href="#" onclick="location.replace(location.href); return false;">Reload the page</a> to update the tabs for Extra schedule.') // the reload below is skipped so this stays readable
        . '</p>';
}
if (($code ?? 0) != 0) {
    echo "<h1>Cron error!</h1><p>" . htmlspecialchars(implode('; ', $out)) . "</p>";
} elseif (!empty($abTabsChanged) && ABSettings::$skipKeptWhy === null) {
    echo "<script>location.replace(location.href);</script>"; // a GET, not a resubmit
}
?>

<form id="abSettingsForm" method="post">
    <?php
    if (isset($_GET['debugForm'])) {
        echo "<input type='hidden' name='debugForm' value='1' />";
    }
    ?>
    <input type="hidden" name="csrf_token" value="<?= _var($var, 'csrf_token') ?>"/>
    <input type="hidden" name="settingsVersion" value="<?= ABSettings::$settingsVersion ?>"/>
    <dl>
        <dt><b>Backup type</b></dt>
        <dd><select id="backupMethod" name="backupMethod" data-setting="<?= htmlspecialchars((string)$abSettings->backupMethod) ?>">
                <option value="stopAll">Stop all containers, backup, start all</option>
                <option value="oneAfterTheOther">Stop, backup, start for each container</option>
                <option value="flashOnly">Flash only</option>
            </select></dd>
    </dl>
    <blockquote class='inline_help'>
        <p>Without snapshots, <b>Stop all</b> keeps every container down for the whole backup, while <b>For each container</b> stops, backs up and starts them one at a time (a group counts as one), so each is down only for its own backup. Containers that were already stopped stay stopped. <b>Flash only</b> backs up just the flash drive: no container is stopped or backed up.</p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt><b>Use snapshots</b></dt>
        <dd><select id="snapshotMode" name="snapshotMode" data-setting="<?= htmlspecialchars((string)$abSettings->snapshotMode) ?>">
                <option value="no">No</option>
                <option value="yes">Yes, on ZFS and btrfs</option>
            </select></dd>
    </dl>
    <blockquote class='inline_help'>
        <p>Stops the containers, snapshots their data and starts them again, then backs up from the snapshot, so they're only down while they stop and start. Works on ZFS and btrfs (a /mnt/user share must be exclusive) when nothing else is mounted inside the volume; otherwise that container stays stopped for its backup, or with <b>Stop all</b> the whole run does. When the snapshot works, post-container and post-backup scripts run with the containers already up.</p>
    </blockquote>

    <?= abRetentionRows($abSettings, false) ?>

    <dl data-ab-flash-off>
        <dt><b>Appdata source(s)</b> Please read the info in the help block!</dt>
        <dd>
            <div style="display: table; width: 300px;"><textarea required id="allowedSources" name="allowedSources"
                                                                 onfocus="$(this).next('.ft').slideDown('fast');"
                                                                 style="resize: vertical; width: 400px;"
                                                                 onchange="document.getElementById('abSettingsForm').requestSubmit();"><?= implode("\r\n", $abSettings->allowedSources) ?></textarea>
                <div class="ft" style="display: none;">
                    <div class="fileTreeDiv"></div>
                    <button onclick="addSelectionToList(this);  return false;">Add to list</button>
                </div>
            </div>
        </dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Please set your appdata paths here. Appdata paths are paths that hold your docker data. The
            default path is <code>/mnt/user/appdata</code> or <code>/mnt/cache/appdata</code>.<br/>
            If you use any other path, put it in here. If you use multiple appdata paths, set every path via the file
            browser or paste it here. <b>Everything within those set paths</b> will be considered "internal" volumes
            (see below).</p>
        <p><b>IMPORTANT:</b> This plugin differentiates between internal and external volume paths.<br/>
            <b>Internal</b> ones are volume mappings, which store the main appdata
            (<code>/mnt/user/appdata/mariadb/</code> would be such a volume). These will always be backed up!<br/>
            <b>External</b> ones are volume mappings, which can hold extra data,
            (<code>/mnt/user/Downloads/jDownloader</code> would be such a volume). These will be backed up optionally
            only.
        </p>
        <p>The plugin detects every volume mapping within your set "appdata source(s)" as internal ones. Everything else
            is detected as external.</p>
        <p>The list of volume mappings is directly read from your container configuration!</p>
    </blockquote>

    <dl>

        <dt><b>Backup destination:</b></dt>
        <dd><input type='text' required class='ftAttach' id="destination" name="destination"
                   value="<?= $abSettings->destination ?>"
                   data-pickfilter="HIDE_FILES_FILTER" data-pickfolders="true"></dd>
    </dl>
    <blockquote class='inline_help'>
        <p>Each run creates a dated <code>ab_YYYYMMDD_HHMMSS</code> folder here. Pick disks other than the ones your appdata is on, such as a share on the array, so one failure can't take both.</p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt><b>Use Compression?</b></dt>
        <dd><select id='compression' name="compression" data-setting="<?= htmlspecialchars((string)$abSettings->compression) ?>"
                    onchange="checkMultiCoreCpuCount();">
                <option value='no'>No</option>
                <option value='yes'>Yes, normal</option>
                <option value='yesMulticore'>Yes, multicore</option>
            </select>
        </dd>
    </dl>
    <blockquote class='inline_help'>
        <p><b>Yes, normal</b> compresses with gzip on one core. <b>Yes, multicore</b> uses zstd on several cores: much faster, but it can slow other services during the backup.</p>
    </blockquote>

    <div id="compressionCpuLimit_dl" data-ab-flash-off>
    <dl>
        <dt><b>How many cores should be used?</b></dt>
        <dd><select id='compressionCpuLimit' name="compressionCpuLimit"
                    data-setting="<?= htmlspecialchars((string)$abSettings->compressionCpuLimit) ?>">
                <option value='0'>All cores</option>
                <?php
                $cores = 0;
                exec("nproc", $cores);
                for ($i = 1; $i < $cores[0]; $i++) {
                    echo "<option value='$i'>$i</option>";
                }
                ?>
            </select>
        </dd>
    </dl>
    <blockquote class='inline_help'>
        <p>How many cores zstd may use with <b>Yes, multicore</b>. All cores is fastest; fewer leaves room for everything else running.</p>
    </blockquote>
    </div>

    <dl data-ab-flash-on>
        <dt><b>Backup the flash drive?</b></dt>
        <dd><select id='flashBackup' name="flashBackup" data-setting="<?= htmlspecialchars((string)$abSettings->flashBackup) ?>"
                    onchange="checkFlashBackupCopy();">
                <option value='yes'>Yes</option>
                <option value='no'>No</option>
            </select></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Puts a zip of your flash drive (Unraid's own flash backup) in each backup set and test-reads it. If the flash drive dies, the Unraid USB Creator can restore it from that zip.</p>
    </blockquote>

    <div id="flashBackupCopy_dl">
    <dl>
        <dt><b>Copy the flash backup to a custom destination</b></dt>
        <dd><input style="width: 500px;" type='text' class='ftAttach' id="flashBackupCopy" name="flashBackupCopy"
                   value="<?= $abSettings->flashBackupCopy ?>"
                   data-pickroot="/mnt/"
                   data-pickfolders/></dd>
    </dl>
    <blockquote class='inline_help'>
        <p>Optional: also copies the flash zip to this folder, for example one that another machine backs up. Leave empty to skip.</p>
    </blockquote>
    </div>

    <dl data-ab-flash-off>
        <dt><b>Backup VM meta?</b></dt>
        <dd><select id='backupVMMeta' name="backupVMMeta" data-setting="<?= htmlspecialchars((string)$abSettings->backupVMMeta) ?>">
                <option value='yes'>Yes</option>
                <option value='no'>No</option>
            </select></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Saves your VM definitions from <code>/etc/libvirt/qemu</code> as <code>vm_meta.tgz</code>. That's only the VM settings: back up the vdisks separately.</p>
    </blockquote>

    <div class="title" onclick="$(this).next().toggle();"><span class="left"><i class="fa fa-cog title"></i>Advanced settings <small>| Some special/dangerous settings - Click to open</small></span>
    </div>
    <div style="display: none;" data-ab-flash-off>
        <blockquote>These settings are the <b>global defaults</b> for all containers. You can adjust them per container
            if you want.
        </blockquote>
        <dl>
            <dt><b>Skip stopping of containers?</b></dt>
            <dd><select id='dontStop' name="defaults[dontStop]"
                        data-setting="<?= htmlspecialchars((string)$abSettings->defaults['dontStop']) ?>">
                    <option value='no'>No</option>
                    <option value='yes'>Yes</option>
                </select>
            </dd>
        </dl>
        <blockquote class='inline_help'>
            <p>Backs up containers while they keep running. Files that change during the backup, databases especially, can leave a broken archive. Each container can override this.</p>
        </blockquote>

        <dl>
            <dt><b>Verify Backup?</b></dt>
            <dd><select id='verifyBackup' name="defaults[verifyBackup]"
                        data-setting="<?= htmlspecialchars((string)$abSettings->defaults['verifyBackup']) ?>">
                    <option value='yes'>Yes</option>
                    <option value='no'>No</option>
                </select>
            </dd>
        </dl>
        <blockquote class='inline_help'>
            <p>After each archive is written, reads it back and compares it with the data it was made from. That takes about as long again (no extra downtime with snapshots), and only verified archives get a checksum.</p>
        </blockquote>

        <dl>
            <dt><b>Ignore errors during backup?</b></dt>
            <dd><select id='ignoreBackupErrors' name="defaults[ignoreBackupErrors]"
                        data-setting="<?= htmlspecialchars((string)$abSettings->defaults['ignoreBackupErrors']) ?>">
                    <option value='yes'>Yes</option>
                    <option value='no'>No</option>
                </select>
            </dd>
        </dl>
        <blockquote class='inline_help'>
            <p>Logs tar errors as info instead of failing the run, so the set isn't marked failed and old sets still get deleted. The affected archive may be incomplete and gets no checksum.</p>
        </blockquote>

        <dl>
            <dt><b>Enable <code>--ignore-case</code> for tar?</b></dt>
            <dd><select id='ignoreExclusionCase' name="ignoreExclusionCase"
                        data-setting="<?= htmlspecialchars((string)$abSettings->ignoreExclusionCase) ?>">
                    <option value='yes'>Yes</option>
                    <option value='no'>No</option>
                </select>
            </dd>
        </dl>
        <blockquote class='inline_help'>
            <p>Exclusions match regardless of upper or lower case, so <code>*.log</code> also leaves out <code>DEBUG.LOG</code>. Applies to every container and to the extra files.</p>
        </blockquote>
    </div>

    <div class="title"><span class="left"><i
                    class="fa fa-clock-o title"></i>Notifications and scheduling</span>
    </div>

    <dl>
        <dt><b>Notification Settings:</b></dt>
        <dd><select id='notification' name="notification" data-setting="<?= htmlspecialchars((string)$abSettings->notification) ?>">
                <option value='<?= ABHelper::LOGLEVEL_ERR ?>'>Errors only</option>
                <option value='<?= ABHelper::LOGLEVEL_WARN ?>'>Warnings and errors</option>
                <option value='disabled'>Disabled</option>
            </select>
        </dd>

        <dt><b>Create success notification:</b></dt>
        <dd><select id='successLogWanted' name="successLogWanted" data-setting="<?= htmlspecialchars((string)$abSettings->successLogWanted) ?>">
                <option value='no'>No</option>
                <option value='yes'>Yes</option>
            </select>
        </dd>

        <dt data-ab-flash-off><b>Send notification if containers were updated:</b></dt>
        <dd data-ab-flash-off><select id='updateLogWanted' name="updateLogWanted" data-setting="<?= htmlspecialchars((string)$abSettings->updateLogWanted) ?>">
                <option value='no'>No</option>
                <option value='yes'>Yes</option>
            </select>
        </dd>

        <dt><b>Scheduled Backup Frequency</b></dt>
        <dd><select id='backupFrequency' name="backupFrequency" onchange="checkBackupFrequency();"
                    data-setting="<?= htmlspecialchars((string)$abSettings->backupFrequency) ?>">
                <option value='disabled'>Disabled</option>
                <option value='daily'>Daily</option>
                <option value='weekly'>Weekly</option>
                <option value='monthly'>Monthly</option>
                <option value='custom'>Custom</option>
            </select>
        </dd>

        <dt><b>Day of Week:</b></dt>
        <dd><select id='backupFrequencyDay' name="backupFrequencyWeekday" class="ab-cron"
                    data-setting="<?= htmlspecialchars((string)$abSettings->backupFrequencyWeekday) ?>">
                <option value='0'>Sunday</option>
                <option value='1'>Monday</option>
                <option value='2'>Tuesday</option>
                <option value='3'>Wednesday</option>
                <option value='4'>Thursday</option>
                <option value='5'>Friday</option>
                <option value='6'>Saturday</option>
                <?= abUnofferedOption($abSettings->backupFrequencyWeekday, 'Weekday') ?>
            </select>
        </dd>

        <dt><b>Day of Month:</b></dt>
        <dd><select id='backupFrequencyDayOfMonth' name="backupFrequencyDayOfMonth" class="ab-cron"
                    data-setting="<?= htmlspecialchars((string)$abSettings->backupFrequencyDayOfMonth) ?>">
                <option value='1'>1st</option>
                <option value='2'>2nd</option>
                <option value='3'>3rd</option>
                <option value='4'>4th</option>
                <option value='5'>5th</option>
                <option value='6'>6th</option>
                <option value='7'>7th</option>
                <option value='8'>8th</option>
                <option value='9'>9th</option>
                <option value='10'>10th</option>
                <option value='11'>11th</option>
                <option value='12'>12th</option>
                <option value='13'>13th</option>
                <option value='14'>14th</option>
                <option value='15'>15th</option>
                <option value='16'>16th</option>
                <option value='17'>17th</option>
                <option value='18'>18th</option>
                <option value='19'>19th</option>
                <option value='20'>20th</option>
                <option value='21'>21st</option>
                <option value='22'>22nd</option>
                <option value='23'>23rd</option>
                <option value='24'>24th</option>
                <option value='25'>25th</option>
                <option value='26'>26th</option>
                <option value='27'>27th</option>
                <option value='28'>28th</option>
                <option value='29'>29th</option>
                <option value='30'>30th</option>
                <option value='31'>31st</option>
                <?= abUnofferedOption($abSettings->backupFrequencyDayOfMonth, 'DayOfMonth') ?>
            </select>
        </dd>

        <dt><b>Hour:</b></dt>
        <dd><input type="number" min="00" max="23" required class="ab-cron" id='backupFrequencyHour' name="backupFrequencyHour"
                   value="<?= htmlspecialchars((string)$abSettings->backupFrequencyHour) ?>"/></dd>

        <dt><b>Minute:</b></dt>
        <dd><input type="number" min="00" max="59" required class="ab-cron" id='backupFrequencyMinute' name="backupFrequencyMinute"
                   value="<?= htmlspecialchars((string)$abSettings->backupFrequencyMinute) ?>"/></dd>

        <dt><b>Custom Cron Entry:</b></dt>
        <dd><input type='text' class="ab-cron" id='backupFrequencyCustom' name="backupFrequencyCustom"
                   value="<?= htmlspecialchars((string)$abSettings->backupFrequencyCustom) ?>"
                   placeholder="Setting this will disable the other options"/></dd>
    </dl>

    <dl>
        <dt><b>Use an extra schedule?</b></dt>
        <dd><select id='extraSchedule' name="extraSchedule" data-setting="<?= htmlspecialchars($abSettings->extraSchedule) ?>">
                <option value='no'>No</option>
                <option value='yes'>Yes</option>
            </select>
        </dd>
    </dl>
    <blockquote class='inline_help'>
        <p>Backs up chosen containers more often than the rest, for example daily, into their own folder. Yes shows the <b>Extra schedule</b> tab after Save.</p>
    </blockquote>


    <div class="title" data-ab-flash-off><span class="left"><i class="fa fa-docker title"></i>Docker specific settings</span></div>

    <p><b>General note</b>: This plugin backs up every unknown (new) container with the default settings, unless
        <b>Skip new containers?</b> is Yes. In this section you can set settings that deviate from the defaults.</p>

    <dl data-ab-flash-off>
        <dt><b>Update containers after backup?</b></dt>
        <dd><select id='updateContainer' name="defaults[updateContainer]"
                    data-setting="<?= htmlspecialchars((string)$abSettings->defaults['updateContainer']) ?>">
                <option value='yes'>Yes</option>
                <option value='no'>No</option>
            </select>
        </dd>
    </dl>
    <blockquote class='inline_help'>
        <p>Default for every container: if an update is available, it's installed right after that container's backup. Each container can override this. Only containers with an Unraid template can be updated, so not the ones made with Docker Compose or <code>docker run</code>.</p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt><b>Skip new containers?</b></dt>
        <?php $abDockerUp = ABHelper::isDockerRunning(); // without Docker, ABSettings::keepListedSkip keeps the saved value ?>
        <dd><select id='defaultSkip' name="defaults[skip]"
                    data-setting="<?= htmlspecialchars((string)$abSettings->defaults['skip']) ?>"<?= $abDockerUp ? '' : ' inert' ?>>
                <option value='no'>No</option>
                <option value='yes'>Yes</option>
            </select>
            <?= $abDockerUp ? '' : '<span class="ab-lock-why">Start Docker to change this</span>' ?>
        </dd>
    </dl>
    <blockquote class='inline_help'>
        <p>Yes gives each container added after you save it <b>Skip?</b> Yes, so the run leaves it alone (no stop, backup or update) until you set it to No. Changing it never changes a container that is already there: each keeps its <b>Skip?</b>.</p>
    </blockquote>

    <div class="ab-docker-cols" data-ab-flash-off>
        <div class="dockerSettings">
            <div class="title"><span class="left"><i class="fa fa-docker title"></i>Per-container settings. <b>Click on container name to open</b></span>
            </div>

            <datalist id="containerGroups">
                <?php
                foreach ($abSettings->getContainerGroups() as $group => $members) {
                    echo "<option value=\"$group\"></option>";
                }
                ?>
            </datalist>

            <?php
            $dockerClient  = new DockerClient();
            $allContainers = $dockerClient->getDockerContainers();
            if (($abRenamed = $abSettings->renamedWarning($allContainers)) !== '') {
                echo '<p class="ab-warn">' . htmlspecialchars($abRenamed) . '</p>';
            }

            $containerHelp = [
                'volumes' => 'This container\'s volume mappings; click one to add it to the exclusions. Folder icon: inside an appdata source, always backed up. Arrow icon: external, backed up only with <b>Save external volumes?</b>',
                'group' => 'Containers in the same group are stopped, backed up and started as one unit, in the group\'s own order. Type a new name to create a group; the <a href="https://forums.unraid.net/topic/137710-plugin-appdatabackup/?do=findComment&amp;comment=1250363" target="_blank">forum hints</a> have examples.',
                'extVolumes' => 'Also backs up this container\'s volumes outside your appdata sources (arrow icon). With No they\'re left out, and the log lists which.',
                'update' => 'If an update is available, installs it right after this container\'s backup. <b>Use standard</b> follows <b>Update containers after backup?</b> Needs an Unraid template.',
                'exclude' => 'Left out of this container\'s archive: one path or pattern per line, such as <code>/mnt/user/appdata/plex/Cache</code> or <code>*.log</code>. Write paths the way the volume is mapped (<code>/mnt/cache/…</code> or <code>/mnt/user/…</code>). Listing a whole volume leaves that volume out.',
                'skipBackup' => 'Stops and starts this container with the others but doesn\'t back it up, for a container that has to be down while the others are backed up. With <b>Skip stopping of container?</b> on, it isn\'t stopped either.',
                'verify' => 'Overrides <b>Verify Backup?</b> in Advanced settings for this container. With No its archive isn\'t checked and gets no checksum.',
                'ignoreErrors' => 'Overrides <b>Ignore errors during backup?</b> in Advanced settings for this container. With Yes, a tar error here is logged as info and doesn\'t fail the run.',
                'dontStop' => 'Leaves this container running while it is backed up. Not recommended: files that change during the backup can leave a broken archive. <b>Use standard</b> follows Advanced settings.',
            ];

            require_once __DIR__ . '/container.php';
            abContainerTools();
            foreach ($allContainers as $container) {
                abContainerPanel($container, $abSettings, $containerHelp);
            }
            ?>

        </div>
        <div class="ab-start-order">
            <div class="title"><span class="left"><i class="fa fa-sort title"></i>Start order</span></div>
            <p>Containers are started in this sequence and stopped in reverse order. When containers are backed up one at a time, each is stopped and started again in turn, from the bottom of the list up.</p>
            <dl>
                <dt><b>Order from:</b></dt>
                <dd><select id="containerOrderMode" name="containerOrderMode" data-setting="<?= htmlspecialchars($abSettings->containerOrderMode) ?>">
                        <option value="custom">Custom list below</option>
                        <option value="unraid">Docker tab order</option>
                    </select></dd>
            </dl>
            <blockquote class='inline_help'>
                <p>By default the backup uses the list below: drag containers in it to change the order. With <b>Docker tab order</b> it follows the order of the Docker tab instead, so drag containers there; the list here is kept but not used. The list shows the order that applies.</p>
            </blockquote>
            <dl>
                <dt><b>Keep Compose stacks together?</b></dt>
                <dd><select id="composeOrder" name="composeOrder" data-setting="<?= htmlspecialchars($abSettings->composeOrder) ?>">
                        <option value="no">No</option>
                        <option value="yes">Yes</option>
                    </select></dd>
            </dl>
            <blockquote class='inline_help'>
                <p>With <b>Yes</b>, a Docker Compose container starts after the ones its <code>depends_on</code> names and stops before them, without waiting for health checks. When containers are backed up one at a time, that only holds inside a group, so each stack is one group for the run: all of it is down until its last container is backed up, or only while it stops and starts if <b>Use snapshots</b> works for all its data. A stack with a container in a group you set stays as you set it, so put all of the stack in that group, or none of it. Recreate a stack after changing its <code>depends_on</code>: until then its containers carry the old one.</p>
            </blockquote>
            <p id="abComposeNote">A run moves a Compose container up from its place here, and in a group's list, when another one depends on it. When containers are backed up one at a time, it also moves a stack's containers next to each other, unless one is in a group you set. The run's log shows the order it used.</p>
            <?php
            /**
             * Each list item carries its place in both orders, so switching "Order from" re-sorts the list without
             * a reload: the custom list comes back as saved, not as the Docker tab order it was shown in.
             */
            $abOrderPositions = function (array $containers, array $order, array $group = []) {
                $pos = [];
                foreach (['custom', 'unraid'] as $mode) {
                    foreach (array_values(ABHelper::sortContainers($containers, $order, false, false, $group, $mode)) as $i => $container) {
                        $pos[($container['isGroup'] ? '__grp__' : '') . $container['Name']][$mode] = $i;
                    }
                }
                return fn($name) => 'data-custom-pos="' . ($pos[$name]['custom'] ?? 0) . '" data-unraid-pos="' . ($pos[$name]['unraid'] ?? 0) . '"';
            };
            ?>
            <input type="hidden" id="containerOrder" name="containerOrder"/>
            <dl class="ab-order-list"><dt>&nbsp;</dt><dd>
            <ul class="sortable" id="containerOrderSortable">
                <?php
                $sortedContainers = ABHelper::sortContainers($allContainers, $abSettings->containerOrder, false, false);
                $abPos            = $abOrderPositions($allContainers, $abSettings->containerOrder);
                foreach ($sortedContainers as $container) {
                    $isGroup = $container['isGroup'];
                    $name         = $container['Name'] ?? key($container);
                    $internalName = $isGroup ? '__grp__' . $name : $name;
                    $image        = htmlspecialchars(empty($container['Icon']) ? '/plugins/dynamix.docker.manager/images/question.png' : $container['Icon'], ENT_QUOTES);
                    $imageHtml    = $isGroup ? '<i class="fa fa-folder" style="padding-right: 10px;"></i>' : '<img src="' . $image . '" height="16" />';
                    $members      = htmlspecialchars(json_encode($isGroup ? array_values($abSettings->getContainerGroups()[$name] ?? []) : [$name]), ENT_QUOTES);
                    echo <<<HTML
<li id="containerOrder_{$internalName}" data-members="$members" {$abPos($internalName)}><span class="ab-drag"><i class="fa fa-sort"></i> $imageHtml $name</span></li>
HTML;

                }
                ?>
            </ul>
            </dd></dl>

            <?php
            foreach ($abSettings->getContainerGroups() as $group => $members) {
                ?>
                <div class="title"><span class="left"><i
                                class="fa fa-sort title"></i>Start order for group <?= $group ?></span></div>
                <p>Containers are started in this sequence and stopped in reverse order.<br/><b>All containers inside a
                        group will be stopped (by their order), backed up and then started again.</b></p>
                <input type="hidden" id="containerGroupOrder_<?= $group ?>" name="containerGroupOrder[<?= $group ?>]"/>
                <dl class="ab-order-list"><dt>&nbsp;</dt><dd>
                <ul class="sortable" id="containerGroupOrder_<?= $group ?>_Sortable">
                    <?php
                    $sortedContainers = ABHelper::sortContainers($allContainers, $abSettings->containerGroupOrder[$group] ?? [], false, false, $members);
                    $abPos            = $abOrderPositions($allContainers, $abSettings->containerGroupOrder[$group] ?? [], $members);
                    foreach ($sortedContainers as $container) {
                        $members = htmlspecialchars(json_encode([$container['Name']]), ENT_QUOTES);
                        $image = htmlspecialchars(empty($container['Icon']) ? '/plugins/dynamix.docker.manager/images/question.png' : $container['Icon'], ENT_QUOTES);
                        echo <<<HTML
<li id="containerGroupOrder[{$group}]={$container['Name']}" data-members="{$members}" {$abPos($container['Name'])}><span class="ab-drag"><i class="fa fa-sort"></i> <img src="$image" height="16" /> {$container['Name']}</span></li>
HTML;

                    }
                    ?>
                </ul>
                </dd></dl>
                <?php
            }
            ?>
        </div>
    </div>

    <div class="title"><span class="left"><i class="fa fa-i-cursor title"></i>Custom scripts | <small><i
                        class="fa fa-info"></i> Scripts must return exit code 0 for success detection // or 2 (for preContainer) to skip backup</small></span>
    </div>

    <blockquote>
        <p>Scripts must be stored outside <code>/boot</code> because the boot drive (FAT32) does not support
            executing scripts from it!</p>
    </blockquote>

    <dl>
        <dt>Pre-run script</dt>
        <dd><input style="width: 500px;" type='text' class='ftAttach' id="preRunScript" name="preRunScript"
                   value="<?= $abSettings->preRunScript ?>"
                   data-pickroot="/mnt/"/></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Runs the selected script BEFORE ANYTHING is done. Sent arguments: <code>pre-run</code>, <code>destination
                path</code></p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt>Pre-backup script</dt>
        <dd><input style="width: 500px;" type='text' class='ftAttach' id="preBackupScript" name="preBackupScript"
                   value="<?= $abSettings->preBackupScript ?>"
                   data-pickroot="/mnt/"/></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Runs the selected script BEFORE the backup starts. Sent arguments: <code>pre-backup</code>, <code>destination
                path</code></p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt>Pre-container-backup script</dt>
        <dd><input style="width: 500px;" type='text' class='ftAttach' id="preContainerBackupScript" name="preContainerBackupScript"
                   value="<?= $abSettings->preContainerBackupScript ?>"
                   data-pickroot="/mnt/"/></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Runs the selected script for each container BEFORE it is stopped. If the script returns <code>2</code>, that
            container is skipped: not stopped and not backed up. Sent arguments: <code>pre-container</code>,
            <code>container name</code></p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt>Stopped-container script</dt>
        <dd><input style="width: 500px;" type='text' class='ftAttach' id="stoppedContainerScript" name="stoppedContainerScript"
                   value="<?= htmlspecialchars($abSettings->stoppedContainerScript) ?>"
                   data-pickroot="/mnt/"/></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Runs the selected script for each container while it is down: right after the run stops it, or when its turn comes
            if it was not running. With <b>Use snapshots</b>, it runs before the snapshot. It also runs for a container set to
            stop/start only. Not for one that keeps running (<b>Skip stopping of container?</b>) or is paused. Its exit code
            cannot skip the container. Sent arguments: <code>stopped-container</code>, <code>container name</code></p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt>Post-container-backup script</dt>
        <dd><input style="width: 500px;" type='text' class='ftAttach' id="postContainerBackupScript" name="postContainerBackupScript"
                   value="<?= $abSettings->postContainerBackupScript ?>"
                   data-pickroot="/mnt/"/></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Runs the selected script for each container immediately AFTER creating the tarfile. Sent arguments: <code>post-container</code>,
            <code>container name</code></p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt>Post-backup script</dt>
        <dd><input style="width: 500px;" type='text' class='ftAttach' id="postBackupScript" name="postBackupScript"
                   value="<?= $abSettings->postBackupScript ?>"
                   data-pickroot="/mnt/"/></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Runs the selected script once, after the last container's backup. With <b>Stop all containers</b> the ones it stopped are still down then, unless snapshots let them start earlier. Sent arguments: <code>post-backup</code>,
            <code>destination path</code></p>
    </blockquote>

    <dl>
        <dt>Post-run script</dt>
        <dd><input style="width: 500px;" type='text' class='ftAttach' id="postRunScript" name="postRunScript"
                   value="<?= $abSettings->postRunScript ?>"
                   data-pickroot="/mnt/"/></dd>
    </dl>

    <blockquote class='inline_help'>
        <p>Runs the selected script AFTER everything is done. Sent arguments: <code>post-run</code>, <code>destination
                path</code>, <code>true|false</code> (true on backup success, false otherwise)</p>
    </blockquote>

    <div class="title"><span class="left"><i class="fa fa-plus-square title"></i>Some extra options</span></div>

    <dl data-ab-flash-off>
        <dt>Include extra files/folders</dt>
        <dd>
            <div style="display: table; width: 300px;"><textarea id="includeFiles" name="includeFiles"
                                                                 onfocus="$(this).next('.ft').slideDown('fast');"
                                                                 style="resize: vertical; width: 400px;"><?= implode("\r\n", $abSettings->includeFiles) ?></textarea>
                <div class="ft" style="display: none;">
                    <div class="fileTreeDiv"></div>
                    <button onclick="addSelectionToList(this);  return false;">Add to list</button>
                </div>
            </div>
        </dd>
    </dl>
    <blockquote class='inline_help'>
        <p>Other files or folders to back up on every run, packed into one <code>extra_files</code> archive in the set. Global exclusions and --ignore-case apply to them too.</p>
    </blockquote>

    <dl data-ab-flash-off>
        <dt>Global exclusion list</dt>
        <dd>
            <div style="display: table; width: 300px;"><textarea id="globalExclusions" name="globalExclusions"
                                                                 style="resize: vertical; width: 400px;"><?= implode("\r\n", $abSettings->globalExclusions) ?></textarea>
            </div>
        </dd>
    </dl>
    <blockquote class='inline_help'>
        <p>With this you can define exclusions which will be used as global exclusion</p>
        <p>You can use parts of paths and/or wildcards like <code>*.png</code>, <code>music/*.m4a</code>,
            <code>logs</code>. Any folder/file paths matching these patterns will be excluded!<br/><b>Put each
                exclusion on a separate line!</b></p>
    </blockquote>

    <dl>
        <dt>Done?</dt>
        <dd><span><input type="submit" value="Save" id="submitBtn"/> <input type="reset" value="Discard"/>
            <button id="manualBackup" class="ab-job" style="margin-left: 15px;" title="Starts a backup now with the saved settings, so save any changes first.">Manual backup</button></span>
        </dd>
    </dl>
</form>

<div class="title"><span class="left"><i class="fa fa-life-ring title"></i>Help & other things</span></div>
<p>If you need assistance, you can ask in the unraid community for help.</p>
<dl>
    <dt>Plugin thread @ Unraid community</dt>
    <dd><a href="<?= ABSettings::$supportUrl ?>" target="_blank">Open</a>
    </dd>

    <dt>Maintainer</dt>
    <dd><span>2022 - now: <a href="https://forums.unraid.net/profile/140912-kluthr/" target="_blank">Robin</a> <a
                href="https://kluthr.de" target="_blank">Kluth</a> | 2015-2022 <a
                href="https://forums.unraid.net/profile/10290-squid/" target="_blank">Andrew Zawadzki</a></span></dd>

    <dt>Want to say "Thank You"?</dt>
    <dd><span>You're welcome! 😊 Thanks for using it! <abbr title="All community developers">We</abbr> make those plugins
        with ❤️ (and a lot of ☕). If you like the work, you can donate via <a
                href="https://www.paypal.com/donate/?hosted_button_id=KE7Z3KLEEY484"
                                                                              target="_blank"><i
                    class="fa fa-paypal"></i> PayPal</a>.</span>
    </dd>

    <dt>GitHub repository</dt>
    <dd><a href="https://github.com/Commifreak/unraid-appdata.backup" target="_blank"><i class="fa fa-github"></i> Open</a>
    </dd>

    <dt>Used IDE</dt>
    <dd>JetBrains PHPStorm ❤️</dd>
</dl>

<script src="<?php autov('/webGui/javascript/jquery.filetree.js') ?>" charset="utf-8"></script>
<script>
    // Greys a start-order entry when none of its containers (data-members) is in the schedule; it stays draggable
    function abGreyOrder(lists, isOut, why) {
        $(lists).children('li').each(function () {
            const members = $(this).data('members') || [];
            const out = members.length > 0 && members.every(isOut);
            $(this).toggleClass('ab-off', out).attr('title', out ? why : null);
        });
    }

    // drives abContainerTools (container.php) on both tabs
    function abListTools() {
        $('.ab-list-tools').each(function () {
            const tools = $(this), rows = tools.parent().find('dl.ab-container-row'), all = tools.find('.ab-skip-all input');
            const shownSelects = () => rows.not('.ab-filtered').find('> dd select');
            const sync = () => {
                const values = shownSelects().map((i, select) => select.value).get();
                const skipped = values.filter(value => value === 'yes').length;
                all.prop({checked: values.length > 0 && skipped === values.length, indeterminate: skipped > 0 && skipped < values.length, disabled: values.length === 0});
            };
            tools.find('.ab-filter').on('input', function () {
                const text = this.value.trim().toLowerCase();
                rows.each(function () {
                    const hide = text !== '' && !this.dataset.abName.toLowerCase().includes(text);
                    $(this).add($(this).next('blockquote.ab-box')).toggleClass('ab-filtered', hide);
                });
                tools.find('.ab-skip-all span').text(text === '' ? 'Skip all' : 'Skip all shown');
                sync();
            }).on('keydown', event => {
                if (event.key === 'Enter' && !event.originalEvent?.isComposing) event.preventDefault(); // would submit the tab's form; jQuery's event has no isComposing
            });
            all.on('change', function () {
                // one change event: its listeners (the tab's start-order greying, sync) re-read every select
                shownSelects().val(this.checked ? 'yes' : 'no').last().trigger('change');
            });
            rows.find('> dd select').on('change', sync);
            sync();
        });
    }

    $(function () {
        // Each tree lists folders from the server, so it is built when its box is first opened, not for every panel on load
        $(document).on('focus', 'textarea', function () {
            $(this).next('.ft').find('.fileTreeDiv:not(.ab-tree-ready)').addClass('ab-tree-ready').fileTree({multiSelect: true});
        });

        $('.ftAttach').fileTreeAttach();
        // Unraid leaves the picker's top to the flow (over its own field in 7.2+'s flex dd) and drifts its left on a
        // reopen, so place it under the field each time; runs after fileTreeAttach's own click handler
        $('.ftAttach').on('click', function () {
            const pos = $(this).position();
            $(this).next('.fileTree').css({left: pos.left, top: pos.top + $(this).outerHeight()});
        });
        $('.ftAttach').attr('placeholder', 'Please click to select');
        $('.sortable').sortable({handle: '.ab-drag'});
        // While the Docker tab order is chosen the lists show it but can't be dragged
        // Switching re-sorts the lists: the Docker tab order, or the custom list with any dragging done since the page loaded
        const abOrderLists = '#containerOrderSortable, [id^="containerGroupOrder_"][id$="_Sortable"]';
        const abLockOrder = (onLoad) => {
            const locked = $('#containerOrderMode').val() === 'unraid';
            $(abOrderLists).each(function () {
                const list = $(this);
                if (locked && !onLoad && !list.hasClass('ab-locked')) {
                    list.children('li').each(function (i) { $(this).attr('data-custom-pos', i); }); // keep what was dragged
                }
                const key = locked ? 'data-unraid-pos' : 'data-custom-pos';
                list.append(list.children('li').get().sort((a, b) => a.getAttribute(key) - b.getAttribute(key)));
            });
            $(abOrderLists).sortable('option', 'disabled', locked).toggleClass('ab-locked', locked);
        };

        /**
         * Select correct setting value
         */
        console.debug('Setting select settings...');
        $('select[data-setting]').each(function (index) {
            const saved = this.getAttribute('data-setting'); // saved text, which a selector could not hold
            console.debug(this.name, saved);
            $(this.options).filter(function () { return this.value === saved; }).prop('selected', true);
        });
        $('.ab-cron').each(abCronCheck).on('input change', abCronCheck); // after the saved values above are selected

        abLockOrder(true);
        $('#containerOrderMode').on('change', () => abLockOrder(false));
        $('#composeOrder').on('change', function () { $('#abComposeNote').toggle(this.value === 'yes'); }).trigger('change');

        const abSkipped = name => $('select[name="containerSettings[' + name + '][skip]"]').val() === 'yes';
        const abGreyMain = () => abGreyOrder('#containerOrderSortable, [id^="containerGroupOrder_"][id$="_Sortable"]', abSkipped, 'Not in the backup: Skip? is Yes');
        abGreyMain();
        $(document).on('change', 'select[name^="containerSettings["][name$="[skip]"]', abGreyMain);
        abListTools(); // after the data-setting values above are applied


        $('#manualBackup').on('click', function () {
            swal({
                title: "Proceed?",
                text: "Are you sure you want to start a manual backup?",
                type: 'warning',
                html: true,
                showCancelButton: true,
                confirmButtonText: "Yep",
                cancelButtonText: "Nah"
            }, function () {
                abStartJob({action: 'manualBackup'});
            });
            return false;
        });


        //if (typeof caPluginUpdateCheck === "function") {
        //    caPluginUpdateCheck("appdata.backup<?= $beta ?>.plg", {name: "Appdata Backup"});
        //}


        checkBackupFrequency();
        abRetention(document.getElementById('retentionMode'));
        checkFlashBackupCopy();
        checkMultiCoreCpuCount();
        checkVolumesForDuplicates();


    });

    // Discard reloads the saved settings: a form reset puts the data-setting selects on their first option, not the saved one
    $(document).on('reset', '#abSettingsForm, #abExtraForm', function () {
        $.cookie('top', $(window).scrollTop()); // as Unraid's refresh(top): its page layout scrolls back to about here on load
        window.location.replace(window.location.pathname + window.location.search);
        return false;
    });

    $('#abSettingsForm').on('submit', function () {
        console.debug("SUBMIT!");
        let mainValue = $('#containerOrderSortable').sortable('serialize', {
            expression: /(.+?)_(.+)/
        });
        console.debug('Main order value: ', mainValue);
        $('#containerOrder').val(mainValue);

        $("input[id^='containerGroupOrder']").each(function (index) {
            console.debug("Processing groupOrder " + $(this).attr('id'));
            let groupValue = $('#' + $(this).attr('id') + '_Sortable').sortable('serialize', {
                expression: /(.+?)=(.+)/
            });
            console.debug('Group order value', groupValue);
            $(this).val(groupValue);
        });
        <?php if(isset($_GET['debugForm'])): ?>
        var w = window.open('', "", "width=600, height=400, scrollbars=yes");
        var html = $('<pre>' + $(this).serialize().replace(/&/g, "\r\n") + '</pre>');
        $(w.document.body).html(html);
        <?php endif; ?>
        console.debug('Final form:', $(this).serialize());
    });

    // Flash only locks the settings its run does not use, and the flash row it always uses; inert, not disabled, so the values are still
    // saved as they are. An extra schedule copies most of these settings from this tab, so with one on nothing is locked
    function abFlashOnly() {
        const on = $('#backupMethod').val() === 'flashOnly' && $('#extraSchedule').val() !== 'yes';
        checkFlashBackupCopy();
        $('.ab-flash-why').remove();
        $('[data-ab-flash-off], [data-ab-flash-on]').each(function () {
            this.inert = on;
            $(this).toggleClass('ab-flash-locked', on);
            // The browser still checks a required field when it is inert, and cannot take the user to it: Save would just do nothing
            $(this).find('[required], [data-ab-required]').each(function () {
                if (on && this.required) { this.required = false; this.setAttribute('data-ab-required', ''); }
                else if (!on && this.hasAttribute('data-ab-required')) { this.required = true; this.removeAttribute('data-ab-required'); }
            });
            if (!on || $(this).is('.ab-docker-cols, #compressionCpuLimit_dl')) return; // their section's row already says why
            const why = $('<span class="ab-flash-why"></span>').text(this.hasAttribute('data-ab-flash-on') ? 'Always backed up with Flash only' : 'Not used with Flash only');
            if ($(this).is('dl')) $(this).children('dd').first().append(why); // under the control, not between the row and its help
            else if ($(this).is('.title')) $(this).after(why);
            else if ($(this).is('dd')) $(this).append(why);
            else if ($(this).is('div')) $(this).prepend(why);
            // a marked dt gets none: its dd carries the note
        });
    }
    // Registered after the page's own ready handler, so it reads the select once data-setting has chosen its option
    $(function () {
        abFlashOnly();
        $('#backupMethod, #extraSchedule').on('change', abFlashOnly);
    });


    function addSelectionToList(element) {
        $el = $(element).prev().find("input:checked");
        $textarea = $(element).parent().prev();
        $('#' + $textarea.attr('id') + 'Own').not(function () { return this.value === 'yes'; }).val('yes').trigger('change'); // as in addVolumeToExclude

        console.debug($el, $textarea);


        if ($el.length !== 0) {
            var checked = $el
                .map(function () {
                    return $(this).parent().find('a:first').attr('rel');
                })
                .get()
                .join('\n');

            if ($textarea.val() === "") {
                $textarea.val(checked);
            } else {
                $textarea.val($textarea.val() + "\n" + checked);
            }
        }
        $(element).parent().slideUp('fast', function () {
            $el.prop('checked', false);
        });
    }

    function addVolumeToExclude(element) {
        $path = $(element).text();
        $excludeTextarea = $('#' + ($(element).data('exclude') || $(element).data('container') + '_exclude')); // data-exclude: the Extra schedule tab's panels
        $('#' + $excludeTextarea.attr('id') + 'Own').not(function () { return this.value === 'yes'; }).val('yes').trigger('change'); // an extra panel's list only counts as Own list

        if ($excludeTextarea.val().split(/\r?\n|\r|\n/g).includes($path)) { // If existing inside textarea
            console.log("Not adding this volume to exclusion: already listed!")
            return;
        }

        if ($excludeTextarea.val() === "") {
            $excludeTextarea.val($path);
        } else {
            $excludeTextarea.val($excludeTextarea.val() + "\n" + $path);
        }
    }

    /** Shows the fields of the chosen Retention (retention.php); hidden ones still save, so an invalid edit goes back to its saved value: it would block Save unseen. A saved value a number box cannot hold is a textarea, never invalid */
    function abRetention(select) {
        const invalid = function () { return !this.checkValidity(); };
        $('#' + select.id + (select.value === 'gfs' ? 'Age' : 'Gfs')).hide().find('input').filter(invalid).val(function () { return this.defaultValue; });
        $('#' + select.id + (select.value === 'gfs' ? 'Gfs' : 'Age')).show();
    }

    const abCronCustom = new RegExp(<?= json_encode(ABCron::custom()) ?>);
    /** Refuses Save while a schedule field holds a time the server would not accept (ABCron::accepts), and :invalid shows it red: a Custom Cron Entry as typed, an Hour or Minute other than digits (the boxes check their range), a saved list value the list does not offer until another is picked */
    function abCronCheck() {
        if (this.type === 'text') {
            this.setCustomValidity(abCronCustom.test(this.value.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '').replace(/[^\x00-\x7f]/g, 'x')) ? '' : 'Not an entry this page accepts: five fields in range, such as 0 2 * * 1-5 (for every day, * rather than 0-7), or @reboot; @daily and the like need ID=name after them'); // as ABCron::accepts() reads it: trim() leaves a no-break space, and preg_match (no /u) reads no non-ASCII byte as a space, where JS \s takes U+00A0
        } else if (this.type === 'number') {
            this.setCustomValidity(/^[0-9]*$/.test(this.value) ? '' : 'A whole number, such as 5'); // the box itself takes 5.0 and 1e1
        } else if (this.tagName === 'SELECT') {
            this.setCustomValidity(this.selectedOptions[0]?.hasAttribute('data-ab-unoffered') ? 'The saved value is not in the list: pick one from it' : '');
        }
    }

    const abCronFields = <?= json_encode(ABCron::fields()) ?>;
    /** Enables only the fields the chosen frequency uses (abCronFields, as the server checks them); prefix = the frequency select's id (backupFrequency or extraFrequency) */
    function checkBackupFrequency(prefix = 'backupFrequency') {
        const used = abCronFields[$('#' + prefix).val()] ?? [];
        [...new Set(Object.values(abCronFields).flat())].forEach(function (field) {
            $('[name="' + prefix + field + '"]').prop('disabled', !used.includes(field));
        });
    }

    function checkFlashBackupCopy() {
        switch ($('#backupMethod').val() === 'flashOnly' ? 'yes' : $('#flashBackup').val()) { // Flash only always backs it up
            case 'no':
                $('#flashBackupCopy').val('');
                $('#flashBackupCopy_dl').fadeOut();
                break;
            case 'yes':
                $('#flashBackupCopy_dl').fadeIn();
                break;
        }
    }

    function checkMultiCoreCpuCount() {
        console.debug('compression setting: ', $('#compression').val());
        if ($('#compression').val() === 'yesMulticore') {
            $('#compressionCpuLimit_dl').fadeIn();
        } else {
            $('#compressionCpuLimit_dl').fadeOut();
        }
    }

    function checkVolumesForDuplicates() {

        let volumeMatrix = [];
        let affectedMappings = [];

        $("code[data-container]").each(function () {
            let container = $(this).data('container');
            let mapping = $(this).text();

            if ($(this).data('excluded')) {
                console.debug('Ignore ' + mapping + ': Excluded!');
                return; // Ignore mapping, its excluded
            }

            if (!$(this).data('internal') && $('#' + container + '_backupExtVolumes').val() == 'no') {
                console.debug('Ignore ' + mapping + ': Is external and external should not be backed up!');
                return;
            }

            console.debug("CV: processing", container, mapping);

            if (volumeMatrix.includes(mapping)) {
                affectedMappings.push(mapping);
                console.debug("CV: mapping affected!");
            } else {
                volumeMatrix.push(mapping);
            }
        });

        console.debug("Volume dup check (affected/matrix): ", affectedMappings, volumeMatrix);

        affectedMappings.forEach(function (element) {
            let codeElems = $('code[data-container]').filter(function () {
                return $(this).text() === element;
            });
            console.debug("Affected (filtered) code elems", codeElems);
            codeElems.each(function () {
                console.debug("Affected Warn display: element/container:", element, $(this).data('container'));
                let nextMultiWarnSpan = $(this).next('.multiVolumeWarn');
                if (nextMultiWarnSpan.length) {
                    $('#containerMultiMappingIssue_' + $(this).data('container')).show();
                    nextMultiWarnSpan.show();
                } else {
                    console.error("MultiWarnSpan not found!");
                }
            });
        });
    }

    function copyConfigFromProd() {
        $.ajax(url, {type: 'POST', data: {action: 'copyConfigFromProd'}}).done(function (data) {
            alert(data);
            window.location.href = window.location;
        }).fail(function (data) {
            alert('Something went wrong :/')
        });
    }
</script>
