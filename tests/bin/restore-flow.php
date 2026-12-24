<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_redfish, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_redfish
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

// Test code: refuse to run outside the command line.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	exit(1);
}

/*
 * Backup and restore with the vault key, and a full table (issue #49 and
 * REQ-QUAL-001). Driven by tests/bin/restore-replay.sh:
 *
 *   setup      collect a fake BMC and create its device
 *   snapshot   record the objects, readings, and RRD files
 *   drift      remove the BMC, its credential, and its device
 *   verify     everything is back; without the matching key collection fails
 *              closed, and with it the password decrypts and reads resume
 *   resumed    the next poll wrote into the restored RRD files
 *   full       a read that cannot be stored keeps the last good readings
 *   recovered  the next read stores the new values, with no cleanup
 *
 * State that must survive the restore is kept in REDFISH_RESTORE_DIR, not in
 * the database; the vault key is there too, as it is outside a database
 * backup. Nothing contacts a real BMC: bmc.test resolves to the fake BMC on
 * loopback through a test resolver. Must parse on PHP 8.0.
 */

chdir(dirname(__DIR__, 4));

require('./include/cli_check.php');

$dir  = (string) getenv('REDFISH_RESTORE_DIR');
$step = isset($argv[1]) ? $argv[1] : '';

if (getenv('REDFISH_TEST_DATABASE') !== 'disposable' || !is_dir($dir) || !in_array($step, array('setup', 'snapshot', 'drift', 'verify', 'resumed', 'full', 'recovered'), true)) {
	fwrite(STDERR, "Set REDFISH_TEST_DATABASE=disposable and REDFISH_RESTORE_DIR, and pass a step\n");
	exit(2);
}

foreach (array('api_device', 'api_graph', 'api_data_source', 'template', 'data_query', 'utility', 'rrd') as $lib) {
	require_once($config['base_path'] . '/lib/' . $lib . '.php');
}

require_once($config['base_path'] . '/plugins/redfish/setup.php');

if (!redfish_boot()) {
	fwrite(STDERR, "PHP 8.2 or later is required\n");
	exit(2);
}

require_once($config['base_path'] . '/plugins/redfish/tests/support/FakeBmc.php');

use Somethingwithproof\Redfish\BmcInput;
use Somethingwithproof\Redfish\BmcRepository;
use Somethingwithproof\Redfish\ClientFactory;
use Somethingwithproof\Redfish\Collector;
use Somethingwithproof\Redfish\CredentialError;
use Somethingwithproof\Redfish\CredentialRepository;
use Somethingwithproof\Redfish\CredentialStore;
use Somethingwithproof\Redfish\DiscoveryRepository;
use Somethingwithproof\Redfish\HealthRepository;
use Somethingwithproof\Redfish\LeaseRepository;
use Somethingwithproof\Redfish\ReadingRepository;
use Somethingwithproof\Redfish\Secret;
use Somethingwithproof\Redfish\SystemClock;

$failures = 0;

function restore_expect($ok, $message) {
	global $failures;

	print ($ok ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
	$failures += $ok ? 0 : 1;
}

function restore_state(array $add = array()) {
	global $dir;

	$file  = $dir . '/state.json';
	$state = is_file($file) ? json_decode((string) file_get_contents($file), true) : array();
	$state = array_merge($state, $add);
	file_put_contents($file, json_encode($state));

	return $state;
}

function restore_key($name) {
	global $dir;

	$file = $dir . '/' . $name . '.key';

	if (!is_file($file)) {
		file_put_contents($file, bin2hex(random_bytes(32)));
		chmod($file, 0600);
	}

	return $file;
}

/** A Thermal and Power fixture with two fans; the first reads $speed percent. */
function restore_fixture($speed) {
	global $dir;

	$base = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/legacy.json'), true);
	$fans = array();

	foreach (array('Fan01' => $speed, 'Fan02' => 31) as $id => $reading) {
		$fans[] = array('MemberId' => $id, 'Name' => 'Fan ' . $id, 'Reading' => $reading, 'ReadingUnits' => 'Percent', 'Status' => array('State' => 'Enabled', 'Health' => 'OK'));
	}

	$base['/redfish/v1/Chassis/1/Thermal']['Fans'] = $fans;
	file_put_contents($dir . '/bmc.json', json_encode($base, JSON_UNESCAPED_SLASHES));

	return $dir . '/bmc.json';
}

/** Saves the BMC under the fake's port and certificate, which change in each step. */
function restore_bmc($fake, $credential, $host = 0, $id = 0) {
	$input = array('name' => 'restore', 'address' => 'bmc.test', 'port' => (string) $fake->port, 'poller_id' => '1', 'host_id' => (string) $host, 'credential_id' => (string) $credential, 'tls_mode' => 'ca_bundle', 'ca_file' => FakeBmc::certs() . '/ca.pem', 'enabled' => 'on');
	$bmc   = BmcInput::parse($input, $id)->bmc;

	if ($bmc === null) {
		throw new RuntimeException('BMC input refused');
	}

	return redfish_bmcs()->save($bmc, 1);
}

/** Runs the collector once with this key file. */
function restore_collect($keyFile) {
	$clock = new SystemClock();

	// The observation time has a resolution of one second.
	sleep(2);

	(new Collector(new BmcRepository(false, $clock), new CredentialStore(new CredentialRepository(false, $clock), $keyFile), new LeaseRepository(false, $clock), new HealthRepository(false), new DiscoveryRepository(false), new ReadingRepository(false), new ClientFactory(FakeBmc::resolver(), 2.0, 5.0, 1048576, true), redfish_settings(), $clock, 'restore-flow'))->run(1, 240, true);
}

function restore_readings($bmc) {
	return db_fetch_assoc_prepared('SELECT member_key, metric, CAST(value AS CHAR) AS value, observed_at FROM plugin_redfish_reading WHERE bmc_id = ? ORDER BY member_key, metric', array($bmc));
}

function restore_health($bmc) {
	return db_fetch_row_prepared('SELECT * FROM plugin_redfish_health WHERE bmc_id = ?', array($bmc));
}

/** What a backup must bring back: the BMC, its secret, readings, device objects by id, and RRD file names. */
function restore_inventory($bmc, $host) {
	$sources = db_fetch_assoc_prepared('SELECT id, data_template_id, snmp_index FROM data_local WHERE host_id = ? ORDER BY id', array($host));

	return array(
		'bmc'         => db_fetch_row_prepared('SELECT id, name, host_id, credential_id, tls_mode FROM plugin_redfish_bmc WHERE id = ?', array($bmc)),
		// Hashed, so the state file and the output hold no ciphertext.
		'secret'      => hash('sha256', serialize(db_fetch_assoc('SELECT * FROM plugin_redfish_secret'))),
		'readings'    => restore_readings($bmc),
		'graphs'      => db_fetch_assoc_prepared('SELECT id, graph_template_id FROM graph_local WHERE host_id = ? ORDER BY id', array($host)),
		'sources'     => $sources,
		'poller_item' => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE host_id = ?', array($host)),
		'rrd_files'   => array_map(function ($row) { return basename(get_data_source_path((int) $row['id'], true)); }, $sources),
	);
}

/** The content hash of each RRD file of the device; the poller recreates a missing file, so names prove nothing. */
function restore_rrd_hashes($host) {
	$hashes = array();

	foreach (db_fetch_assoc_prepared('SELECT id FROM data_local WHERE host_id = ? ORDER BY id', array($host)) as $row) {
		$path = get_data_source_path((int) $row['id'], true);
		$hashes[basename($path)] = is_file($path) ? hash_file('sha256', $path) : '';
	}

	return $hashes;
}

/** RRD files of the device that hold an update made at or after $since. */
function restore_written($host, $since) {
	$written = 0;

	foreach (db_fetch_assoc_prepared('SELECT id FROM data_local WHERE host_id = ?', array($host)) as $row) {
		$path = get_data_source_path((int) $row['id'], true);
		$out  = is_file($path) ? (string) shell_exec(escapeshellarg(read_config_option('path_rrdtool')) . ' lastupdate ' . escapeshellarg($path) . ' 2>&1') : '';
		$written += preg_match('/^(\d+):/m', $out, $m) === 1 && (int) $m[1] >= $since ? 1 : 0;
	}

	return $written;
}

/** The fan speed the script server answers, from a new process with no cached rows. */
function restore_fan($host) {
	global $config;

	return trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -q ' . escapeshellarg($config['base_path'] . '/plugins/redfish/scripts/ss_redfish_members.php') . ' ' . (int) $host . ' fan get fan_percent 1/fan/Fan01'));
}

$state      = restore_state();
$bmc        = isset($state['bmc']) ? (int) $state['bmc'] : 0;
$host       = isset($state['host']) ? (int) $state['host'] : 0;
$credential = isset($state['credential']) ? (int) $state['credential'] : 0;

switch ($step) {
	case 'setup':
		// The poll starts the collector for every enabled BMC.
		db_execute("UPDATE plugin_redfish_bmc SET admin_state = 'disabled'");

		$repository = new CredentialRepository(false, new SystemClock());
		$credential = $repository->save(0, 'restore-' . bin2hex(random_bytes(3)), FakeBmc::USER, 1);
		(new CredentialStore($repository, restore_key('site')))->storePassword($credential, new Secret(FakeBmc::PASSWORD), 1);

		$fake      = new FakeBmc(restore_fixture(30));
		$bmc       = restore_bmc($fake, $credential);
		restore_collect(restore_key('site'));
		$host      = redfish_provisioner()->create(redfish_bmcs()->find($bmc), 1);
		db_execute("UPDATE plugin_redfish_bmc SET admin_state = 'disabled'");
		restore_state(array('bmc' => $bmc, 'host' => $host, 'credential' => $credential, 'started' => time()));
		restore_expect(restore_health($bmc)['failure_class'] === '' && $host > 0, 'a collected BMC with a device exists before the backup');

		break;
	case 'snapshot':
		$inventory = restore_inventory($bmc, $host);
		restore_expect(count($inventory['sources']) > 0 && restore_written($host, (int) $state['started']) === count($inventory['sources']), 'the poll before the backup wrote every RRD file of the device: ' . count($inventory['sources']));
		restore_expect(restore_fan($host) === '30', 'the device answers the fan speed before the backup');
		restore_state(array('inventory' => $inventory, 'rrd_hashes' => restore_rrd_hashes($host)));

		break;
	case 'drift':
		api_device_remove($host);
		redfish_bmcs()->delete($bmc, 1);
		db_execute('DELETE FROM plugin_redfish_secret');
		db_execute('DELETE FROM plugin_redfish_credential');
		$left = restore_inventory($bmc, $host);
		restore_expect(empty($left['bmc']) && $left['graphs'] === array() && $left['readings'] === array(), 'after the backup the BMC, its credential, and its device were removed');

		break;
	case 'verify':
		$inventory = restore_inventory($bmc, $host);

		foreach ($state['inventory'] as $name => $expected) {
			restore_expect($inventory[$name] === $expected, "the restore brought back $name exactly");
		}

		restore_expect(count($state['rrd_hashes']) > 0 && restore_rrd_hashes($host) === $state['rrd_hashes'], 'the restore brought back the content of every RRD file');

		restore_expect((new \Somethingwithproof\Redfish\Schema(false))->isCurrent(), 'the restored plugin schema is current');

		$last = (int) restore_health($bmc)['last_success'];
		$fake = new FakeBmc(restore_fixture(30));
		restore_bmc($fake, $credential, $host, $bmc);

		foreach (array('no key file' => $dir . '/absent.key', 'another key' => restore_key('other')) as $what => $keyFile) {
			restore_collect($keyFile);
			$failure = restore_health($bmc)['failure_class'];
			restore_expect($failure === 'credential_unavailable', "with $what the read fails as credential_unavailable: $failure");
			restore_expect($fake->state()['log'] === array(), "with $what the BMC is not contacted");
			restore_expect(restore_readings($bmc) === $inventory['readings'], "with $what the stored readings do not change");
		}

		try {
			$password = (new CredentialStore(new CredentialRepository(false, new SystemClock()), restore_key('site')))->resolve($credential)['password']->reveal();
		} catch (CredentialError $e) {
			$password = '';
		}

		restore_expect(hash_equals(FakeBmc::PASSWORD, $password), 'with the matching key the restored password decrypts');
		restore_collect(restore_key('site'));
		$health = restore_health($bmc);
		restore_expect($health['failure_class'] === '' && $last > 0 && (int) $health['last_success'] > $last, 'with the matching key the collector reads the BMC again');
		db_execute("UPDATE plugin_redfish_bmc SET admin_state = 'disabled'");
		restore_state(array('restored' => time()));

		break;
	case 'resumed':
		$inventory = restore_inventory($bmc, $host);
		unset($inventory['readings'], $state['inventory']['readings']);
		restore_expect($inventory === $state['inventory'], 'the poll after the restore added and removed no object');
		restore_expect(restore_written($host, (int) $state['restored']) === count($inventory['sources']), 'the poll after the restore wrote into every restored RRD file');

		break;
	case 'full':
		// The shell script has made the reading table refuse rows, as a full
		// table or disk does. The fan now runs faster, so a stored read shows.
		$before = restore_readings($bmc);
		$last   = restore_health($bmc)['last_success'];
		$fake   = new FakeBmc(restore_fixture(77));
		restore_bmc($fake, $credential, $host, $bmc);
		restore_collect(restore_key('site'));
		restore_expect($fake->state()['log'] !== array(), 'the BMC was read while the table was full');
		restore_expect(restore_health($bmc)['last_success'] === $last, 'a read that cannot be stored does not count as a success');
		restore_expect(restore_readings($bmc) === $before && restore_fan($host) === '30', 'the readings of the last good read are all still there');

		db_execute_prepared('UPDATE plugin_redfish_reading SET observed_at = observed_at - 86400 WHERE bmc_id = ?', array($bmc));
		restore_expect(restore_fan($host) === 'U', 'once those readings are old the device answers unknown, not zero');

		break;
	case 'recovered':
		// The failed run could not record that it closed its session. This
		// BMC hands out the same session id again, so the collector must not
		// take the session it just opened for the leftover one.
		$fake = new FakeBmc(restore_fixture(77));
		restore_bmc($fake, $credential, $host, $bmc);
		restore_collect(restore_key('site'));
		restore_expect(restore_health($bmc)['failure_class'] === '' && restore_fan($host) === '77', 'the next read stores the new fan speed with no cleanup');

		api_device_remove($host);
		redfish_bmcs()->delete($bmc, 1);

		break;
}

exit($failures > 0 ? 1 : 0);
