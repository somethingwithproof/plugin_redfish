# Redfish operator guide

This guide covers the development version of plugin_redfish after milestones 2 and 3. There is no tagged release yet. CI tests Cacti 1.2.31 and the current 1.2.x branch on PHP 8.2 through 8.5, including the plugin's install and graph flows. Those jobs use fixture BMCs and the DMTF Redfish mockup server; they do not qualify a real vendor or firmware line.

## Before installing

- Use Cacti 1.2.31 or later and PHP 8.2 or later. The plugin deliberately refuses to install or enable on PHP versions below 8.2.
- The assigned Cacti poller needs access to the BMC management network. Redfish uses HTTPS on TCP port 443 by default. Read-only IPMI fallback is off by default. If you enable it for a BMC, that poller also needs `ipmitool` and access to UDP port 623 on that BMC.
- Choose an account that can read the resources the plugin collects. Do not use an administrator account. Vendor-specific role names and permissions are not qualified against real BMC firmware yet; verify the account against the resources your BMC exposes.
- Decide how the poller and web server will read the credential key, and how the database and that key will be backed up together.

## Install and prepare the vault

Install the plugin under Cacti's `plugins/redfish` directory, then enable it through Cacti's Plugin Management page. The plugin checks its PHP requirement and creates its tables through Cacti's plugin API. After enabling it, open **Configuration → Settings → Redfish** and set the vault key path if you are not using `/etc/cacti/redfish-vault.key`.

Create a 32-byte random key outside the web root. For a hexadecimal key file:

```sh
openssl rand -hex 32
```

Write the output to the configured path with permissions that let the web server and poller read it but prevent other users from reading or replacing it. Keep the containing directory writable only by root and the service account that owns the key. The plugin does not create or repair the key file. Back up the key with the Cacti database; a database restore without the matching key cannot decrypt stored passwords.

Set the collector budget below Cacti's poller interval. The defaults are a 300-second collection interval and a 240-second collector budget. The collector handles unfinished BMCs on a later run. Keep the rediscovery interval, worker count, connection timeout, request timeout, and response-size limit appropriate for the management network; the settings page gives the valid range and default for each.

## Configure TLS and register a BMC

Keep certificate verification enabled. Use a CA bundle for a private certificate authority or pin the BMC's SPKI SHA-256 fingerprint. A per-BMC unverified setting disables peer verification for that BMC and leaves a warning on the health page; use it only as a temporary diagnostic exception on an isolated management network.

Create a credential entry with the read-only account and password. Then add the BMC with its DNS name or management address, HTTPS port, credential, and TLS mode. Import files must refer to credentials by name and must not contain passwords. CSV import is an administrator action; review the rows and target addresses before importing.

The BMC form and health page show collection state and data age. Investigate authentication, TLS, DNS, timeout, response-size, and stale-data warnings before creating alert thresholds. The current code has not been qualified against real BMC firmware. The vendor matrix in [research/vendor-matrix.md](research/vendor-matrix.md) records what is known and what remains unverified; do not infer firmware support from the mockup CI job.

## Create a device and graphs

On the BMC's page, choose **Create Device** to make a separate Cacti device, or **Add Graphs** to attach BMC queries to an existing server device. Review the plan before confirming. The plugin does not probe the BMC through Cacti's device availability checks. The creator needs both Redfish administration access and the Cacti device-management permission. A new device that the creator cannot see is rolled back.

After provisioning, use Cacti's graph creation flow to add the Redfish summary and member graphs. A BMC member that becomes absent or disappears reads as unknown (`U`); the plugin keeps its graph and RRD history. After a firmware update or component replacement, run **Add Graphs** again to reindex current members. Remove obsolete graphs manually only after their history is no longer needed.

When a fan or power supply that was read before is still listed by the BMC but no longer answers, the node health and its counts read as unknown (`U`), unless another component is already at least as bad as the last known health. This ends when the BMC answers for the component again or stops listing it. Until then the plugin discovers the BMC again on every read, which takes more requests. The same applies when Redfish is unavailable and the IPMI fallback cannot read a known fan or power supply; that ends when either of them can read it again. The last known health is kept on the poller that reads the BMC, so it is missing right after a BMC moves to another poller.

### Reindex graphs for array-based readings

If a BMC reports a source such as `Thermal#/Temperatures/0`, an older graph indexed as `1/temperature/Thermal` may contain readings from different sensors. After the next complete collection, run **Add Graphs** again and create new graphs for the individual sensors. Keep the old graph and RRD for reference. Its history cannot be assigned reliably to one sensor. Check any thresholds that still target the old data source.

Individual sensor paths keep their indexes. Array entries get separate indexes from a nonnumeric member ID or a name. The plugin skips entries with missing or duplicate identifiers and withholds array-based indexes when the list exceeds 128 members. This behavior has been tested with synthetic payloads.

## Configure alerts

Redfish summary and per-member values are ordinary Cacti data sources. Create Thold thresholds for the values that matter to the site and use Maint schedules to suppress notifications during planned work. Choose a threshold duration of at least one collector interval so a repeated poll of the same cached reading does not appear to be a new observation. Keep the `age` threshold enabled if you need to detect a BMC that has stopped answering. Verify a threshold's firing and recovery behavior with your own Thold and Maint versions before relying on it operationally.

## Back up, restore, and handle failures

Back up the Cacti database, the Cacti configuration, the `rra/` files, and the exact vault key file as one recovery set. Store the key backup separately from the database backup and restrict access to each copy. Test restoration in a non-production Cacti instance before relying on the backup. Restoring only the database or losing the key requires re-entering BMC passwords; restoring the database without its RRD files loses graph history. On MySQL, back up with MySQL's own `mysqldump`: a dump made with `mariadb-dump` cannot be restored to MySQL.

For a restore drill, create an isolated Cacti instance with the same plugin version and restore copies of the database, Cacti configuration, and `rra/` files. Change the copied Cacti configuration to use the restored database host and database name. Before starting Cacti, apply a network rule that denies the test instance access to the production database and confirm that a connection attempt to that production host is blocked. Allow access only to the restored database.

Install the matching vault key at the configured path and preserve its owner and restrictive permissions. Before contacting any BMC, use a temporary administrator-only PHP check to call the plugin's `CredentialStore::resolve()` for one restored credential. Discard the returned password immediately and record only success or failure; do not print or log the secret. The plugin has no UI action for this credential-only check. Then register a dedicated fixture BMC that the isolated instance can reach, using a fixture-only credential. Keep production BMC addresses disabled and unreachable from the test instance; do not send production credentials to the fixture. Record the credential-check result separately from fixture collection. Confirm that collection completes, the health page reports a current read, and a restored graph still has its history.

Then repeat with the key unavailable: collection must fail closed, the Cacti pages must remain available, and the health page must report the credential failure. Record the Cacti, PHP, database, and plugin versions and the outcomes; do not put the key or passwords in the report. CI runs a drill with a fake BMC on a disposable Cacti (`tests/bin/restore-replay.sh`): restore, a missing key, another key, and the matching key. It does not replace a drill on your own site.

If the key is missing, unreadable, or invalid, collection fails closed; do not replace it with a new key and expect existing credentials to work. Restore the matching key or re-enter credentials. If a BMC is unavailable, the plugin retains cached readings and marks them stale; stale values become unknown rather than zero. Check the health page, poller logs, DNS, management-network reachability, account access, and certificate trust. Do not disable TLS verification globally to work around a certificate problem.

Disabling the plugin stops collection. On uninstall, the default is to keep the plugin's tables. The uninstall setting can request table removal; export any needed BMC and credential metadata first. The plugin leaves Cacti devices, graphs, and BMC configuration in place. Removing the plugin does not shut down or reconfigure a BMC.

## Compatibility and qualification limits

No real vendor firmware line is currently declared supported. The development suite includes hand-written Dell, HPE, and Lenovo shapes and the DMTF mockup server, but those are test inputs, not real-device qualification. OpenBMC and other vendor families also need redacted captures and fixture runs before support can be stated. See [research/vendor-matrix.md](research/vendor-matrix.md) and issue [#19](https://github.com/somethingwithproof/plugin_redfish/issues/19).

The plugin is not yet released. Phase 1 pilot reports, real-BMC latency measurements, backup/restore drills, and security qualification remain open. Do not use the current development build as evidence that a particular BMC, firmware, fleet size, or recovery procedure has been qualified.
