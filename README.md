# Appdata Backup

A backup plugin for your Docker containers' appdata and templates, and some more. For Unraid 6.12 and later; support is in the [forum thread](https://forums.unraid.net/topic/137710-plugin-appdatabackup/).

![GitHub all releases](https://img.shields.io/github/downloads/Commifreak/unraid-appdata.backup/total)

| | Release | Downloads |
|---|---|---|
| Stable | ![GitHub release (latest by date)](https://img.shields.io/github/v/release/Commifreak/unraid-appdata.backup) | ![GitHub release (latest by date)](https://img.shields.io/github/downloads/Commifreak/unraid-appdata.backup/latest/total) |
| Beta (if newer than stable) | ![GitHub release (latest by date including pre-releases)](https://img.shields.io/github/v/release/Commifreak/unraid-appdata.backup?include_prereleases) | ![GitHub release (latest by date including pre-releases)](https://img.shields.io/github/downloads-pre/Commifreak/unraid-appdata.backup/latest/total) |

- Backs up each container's appdata into its own archive, plus the container templates; volumes outside your appdata folders too, if you want
- Optional compression (gzip, or zstd on as many cores as you choose) and a verify of each archive
- Stops containers for their backup and starts them again: all at once or one after the other, in the plugin's order or the Docker tab's, with their autostart delays; Compose containers can follow their `depends_on` (one after the other: only inside a group)
- Containers that use another container's network start after it; running ones are restarted when it restarts; when the run's update recreates it, the running ones and the ones the run starts are rebuilt from their Unraid template once it runs again (6.12.4 and later), when that template names the image they run now (and does not force a pull with `--pull=always`) and plainly puts them on the recreated container's network: Network Type Container on 7.0 and later, or one plain `--net=container:<name>` (or `--network=`) in Extra Parameters. Any other one is left as it is, with an error that says what to do; a paused one gets a warning to restart or rebuild it after unpausing
- With "Use snapshots" (ZFS or btrfs), containers start again as soon as their snapshot is taken
- Updates containers after their backup, when an update is available
- Also backs up the flash drive (with an optional second copy), VM meta and any extra files or folders; or only the flash drive
- Runs on a schedule, an optional extra one, or by hand; deletes backups older than x days while keeping a minimum number
- Exclusions per container and for all; per-container settings to skip, keep running, ignore errors or group containers
- Your own scripts at each stage of a run, and notifications
- A Status tab with the live log, Abort, the last and next run and the free space at the destination
- A Restore tab puts appdata (in place or elsewhere), templates, extra files, VM meta and the plugin's config back
