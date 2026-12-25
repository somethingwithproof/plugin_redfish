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

use Somethingwithproof\Redfish\AdminState;
use Somethingwithproof\Redfish\Bmc;
use Somethingwithproof\Redfish\BmcHealth;
use Somethingwithproof\Redfish\BmcRepository;
use Somethingwithproof\Redfish\CactiObjectRepository;
use Somethingwithproof\Redfish\CascProvider;
use Somethingwithproof\Redfish\Cli;
use Somethingwithproof\Redfish\ClientFactory;
use Somethingwithproof\Redfish\Collector;
use Somethingwithproof\Redfish\CredentialRepository;
use Somethingwithproof\Redfish\CredentialStore;
use Somethingwithproof\Redfish\DeviceScope;
use Somethingwithproof\Redfish\DiscoveryRepository;
use Somethingwithproof\Redfish\Endpoint;
use Somethingwithproof\Redfish\FailureClass;
use Somethingwithproof\Redfish\FixedClock;
use Somethingwithproof\Redfish\FreshnessEvaluator;
use Somethingwithproof\Redfish\HealthRepository;
use Somethingwithproof\Redfish\HttpResponse;
use Somethingwithproof\Redfish\IpmiClient;
use Somethingwithproof\Redfish\LeaseRepository;
use Somethingwithproof\Redfish\MaintRepository;
use Somethingwithproof\Redfish\MaintWindow;
use Somethingwithproof\Redfish\NodeCacheRepository;
use Somethingwithproof\Redfish\Rack;
use Somethingwithproof\Redfish\RackRepository;
use Somethingwithproof\Redfish\Reachability;
use Somethingwithproof\Redfish\ReadingRepository;
use Somethingwithproof\Redfish\Resolver;
use Somethingwithproof\Redfish\Schema;
use Somethingwithproof\Redfish\Secret;
use Somethingwithproof\Redfish\Settings;
use Somethingwithproof\Redfish\TemplateInstaller;
use Somethingwithproof\Redfish\TlsMode;
use Somethingwithproof\Redfish\TransportError;
use Somethingwithproof\Redfish\Vault;
use Somethingwithproof\Redfish\VaultKey;

beforeEach(function () {
	$GLOBALS['__redfish_db_rows'] = [];
	$GLOBALS['__redfish_db_exec'] = [];
	$GLOBALS['__redfish_db_fail'] = [];
	$GLOBALS['__redfish_log']     = [];
	$GLOBALS['__redfish_options'] = [];
});

/**
 * Create a temporary valid vault key file in a 0700 directory.
 */
function redfish_test_key_file(): string {
	$base = realpath(sys_get_temp_dir()) ?: sys_get_temp_dir();
	$dir  = $base . '/redfish-unit-key-' . getmypid();

	if (!is_dir($dir)) {
		mkdir($dir, 0700, true);
	}

	chmod($dir, 0700);
	$path = $dir . '/vault.key';
	file_put_contents($path, bin2hex(random_bytes(32)));
	chmod($path, 0600);

	return $path;
}

/** @return array{Collector, FixtureTransport, string, FixedClock} */
function redfish_fixture_collector(?IpmiClient $ipmi = null): array {
	$keyFile  = redfish_test_key_file();
	$key      = VaultKey::fromFile($keyFile);
	$entry    = (new Vault($key))->encrypt(new Secret('ro-pass-123'), 1, CredentialRepository::PASSWORD);
	$clock    = new FixedClock(1_800_000_000);
	$settings = Settings::fromRow(['redfish_vault_key_file' => $keyFile]);

	$transport = new FixtureTransport('dell-subsystem');
	$transport->sessions['/redfish/v1/SessionService/Sessions/old'] = 'old-tok';

	$resolver = new class implements Resolver {
		public function resolve(string $host): array {
			return ['192.0.2.10'];
		}
	};

	$factory = new ClientFactory($resolver, 5.0, 20.0, 2097152, false, static fn (Endpoint $e): FixtureTransport => $transport);

	$GLOBALS['__redfish_db_rows'] = [
		'FROM plugin_redfish_bmc WHERE poller_id = ?' => [
			['id' => 1, 'name' => 'idrac-01', 'address' => '192.0.2.10', 'port' => 443, 'protocols' => 'redfish,ipmi', 'poller_id' => 1, 'host_id' => 10, 'credential_id' => 1, 'tls_mode' => 'system', 'ca_file' => '', 'pin_sha256' => '', 'basic_fallback' => 'on', 'admin_state' => 'enabled'],
		],
		'FROM plugin_redfish_lease WHERE bmc_id = ?' => [[1]],
		'SELECT acquired_at FROM plugin_redfish_lease' => [[0]],
		'FROM plugin_redfish_health WHERE bmc_id = ?' => [
			['bmc_id' => 1, 'reachability' => 'never', 'session_pending' => 'on', 'session_uri' => '/redfish/v1/SessionService/Sessions/old', 'sessions_lost' => 0, 'failures' => 0, 'backoff_until' => 0],
		],
		'FROM plugin_redfish_credential WHERE id = ?' => [
			['id' => 1, 'name' => 'ro', 'username' => 'monitor', 'revision' => 1, 'created_at' => 1, 'updated_at' => 1],
		],
		'FROM plugin_redfish_secret WHERE credential_id = ?' => [
			['nonce' => $entry->nonce, 'ciphertext' => $entry->ciphertext, 'tag' => $entry->tag, 'key_id' => $entry->keyId],
		],
		'FROM plugin_redfish_discovery WHERE bmc_id = ?' => [],
	];

	$ipmi ??= new IpmiClient(runner: static fn (array $args, array $env, int $timeout): array => [
		'exit'   => 0,
		'stdout' => "Inlet Temp | 23 | degrees C | ok\nFan1 | 5200 | RPM | ok\nPwr Consumption | 280 | Watts | ok\n",
		'stderr' => '',
	]);

	$collector = new Collector(
		new BmcRepository(false, $clock),
		new CredentialStore(new CredentialRepository(false, $clock), $keyFile),
		new LeaseRepository(false, $clock),
		new HealthRepository(false),
		new DiscoveryRepository(false),
		new ReadingRepository(false),
		$factory,
		$settings,
		$clock,
		'p1w1',
		$ipmi
	);

	return [$collector, $transport, $keyFile, $clock];
}

it('collects end-to-end with Collector using FixtureTransport, handling session login, discovery, stale session sweep, backoff, and IPMI fallback', function () {
	[$collector, $transport, $keyFile] = redfish_fixture_collector();

	expect(Collector::dueAfter(300))->toBe(270)
		->and(Collector::backoff(300, 1, 0))->toBe(300)
		->and(Collector::backoff(300, 2, 0))->toBe(600)
		->and(Collector::backoff(300, 10, 9000))->toBe(Collector::BACKOFF_CAP);

	$run = $collector->run(1, 240, true);
	expect($run['bmcs'])->toBe(1)
		->and($run['collected'])->toBe(1)
		->and($run['stopped_early'])->toBeFalse()
		->and($transport->sessions)->toBe([]);

	// Session budget exceeded stops login immediately.
	$bmc = new Bmc(1, 'idrac-01', '192.0.2.10', 443, 1, 10, 1, TlsMode::System, '', '', true, AdminState::Enabled, true);
	expect($collector->collect($bmc, new BmcHealth(1, sessionsLost: Collector::SESSION_BUDGET)))->toBe(0);

	// Auth-failed hold skips without contacting BMC.
	expect($collector->collect($bmc, new BmcHealth(1, reachability: Reachability::AuthFailed, authCredentialId: 1, authRevision: 1)))->toBeNull();

	// Redfish unavailable triggers IPMI fallback cleanly.
	$transport->override['GET /redfish/v1/'] = new TransportError(FailureClass::ConnectRefused, 'refused');
	$ipmiReqs                                = $collector->collect($bmc, new BmcHealth(1));
	expect($ipmiReqs)->toBe(1);

	// Basic fallback when session POST returns 404.
	unset($transport->override['GET /redfish/v1/']);
	$transport->override['POST /redfish/v1/SessionService/Sessions'] = new HttpResponse(404, [], '{}');
	$basicReqs                                                        = $collector->collect($bmc, new BmcHealth(1));
	expect($basicReqs)->toBeGreaterThan(0);

	// Lost session POST response increments sessionsLost.
	$transport->override['POST /redfish/v1/SessionService/Sessions'] = new TransportError(FailureClass::Timeout, 'timed out', true);
	$collector->collect($bmc, new BmcHealth(1));

	// Credential unavailable path.
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_credential WHERE id = ?'] = [];
	expect($collector->collect($bmc, new BmcHealth(1)))->toBe(0);

	@unlink($keyFile);
});

it('keeps its own session when the BMC gives it the path of a leftover one', function () {
	[$collector, $transport, $keyFile] = redfish_fixture_collector();
	$bmc  = new Bmc(1, 'idrac-01', '192.0.2.10', 443, 1, 10, 1, TlsMode::System, '', '', true, AdminState::Enabled, false);
	$path = '/redfish/v1/SessionService/Sessions/1';

	// The BMC no longer has the old session, and numbers the new one alike.
	$transport->sessions = [];

	try {
		$collector->collect($bmc, new BmcHealth(1, sessionUri: $path));
		$log = $transport->log();

		// Closed once, after every reading.
		expect(array_keys($log, 'DELETE ' . $path, true))->toBe([count($log) - 1])
			->and(count($log))->toBeGreaterThan(5)
			->and($transport->sessions)->toBe([]);
	} finally {
		@unlink($keyFile);
	}
});

/** Cache the plan and return only the member and reading writes from this poll. */
function redfish_poll_fixture(Collector $collector, FixedClock $clock): array {
	$GLOBALS['__redfish_db_exec'] = [];
	expect($collector->run(1, 240, true)['collected'])->toBe(1);
	$rows = [];

	foreach ($GLOBALS['__redfish_db_exec'] as ['sql' => $sql, 'params' => $params]) {
		if (str_starts_with($sql, 'REPLACE INTO plugin_redfish_discovery')) {
			$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_discovery WHERE bmc_id = ?'] = [[
				'fingerprint' => $params[1], 'family' => $params[5], 'plan' => $params[11], 'discovered_at' => $params[14],
			]];
		} elseif (str_starts_with($sql, 'UPDATE plugin_redfish_discovery SET stale')) {
			$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_discovery WHERE bmc_id = ?'][0]['stale'] = 'on';
		} elseif (str_starts_with($sql, 'INSERT INTO plugin_redfish_member')) {
			$rows[$params[1]]['presence'] = $params[6];
		} elseif (str_starts_with($sql, 'REPLACE INTO plugin_redfish_reading')) {
			$rows[$params[1]][$params[2]] = $params[3];
		}
	}

	$clock->advance(300);

	return $rows;
}

it('never attributes power readings from a removed supply to its replacement', function (bool $keepMetrics) {
	[$collector, $transport, $keyFile, $clock] = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';
	$path = '/redfish/v1/Chassis/System.Embedded.1/PowerSubsystem/PowerSupplies/PSU.Slot.1';
	$slot = 'System.Embedded.1/psu/PSU.Slot.1';

	// Omitting a write leaves the previous value in the cache.
	$watts = [];
	$read = function () use ($collector, $clock, $slot, &$watts) {
		$watts = redfish_poll_fixture($collector, $clock)[$slot] + $watts;

		return [$watts['psu_input_watts'], $watts['psu_output_watts']];
	};

	try {
		expect($read())->toBe([160.0, 145.0]);

		if ($keepMetrics) {
			// A temporary failure on the same supply leaves its last sample to age.
			$transport->override[$path . '/Metrics'] = new HttpResponse(503, [], '{}');
			expect($read())->toBe([160.0, 145.0]);
			unset($transport->override[$path . '/Metrics']);

			// A cached metrics target is no longer usable if the link is empty.
			$transport->resources[$path]['Metrics'] = ['@odata.id' => ''];
			expect($read())->toBe([null, null]);
			$transport->resources[$path]['Metrics'] = ['@odata.id' => $path . '/Metrics'];
			expect($read())->toBe([160.0, 145.0]);
		}

		$transport->resources[$path]['Status'] = ['State' => 'Absent'];
		$transport->resources[$path . '/Metrics']['InputPowerWatts']['Reading'] = 0;
		$transport->resources[$path . '/Metrics']['OutputPowerWatts']['Reading'] = 0;

		if (!$keepMetrics) {
			unset($transport->resources[$path]['Metrics']);
			// Rebuild the plan during the absence and cache it for the replacement.
			unset($GLOBALS['__redfish_db_rows']['FROM plugin_redfish_discovery WHERE bmc_id = ?']);
		}

		$absent = $read();
		$transport->resources[$path]['Status'] = ['State' => 'Enabled', 'Health' => 'OK'];
		unset($transport->resources[$path]['Metrics']);

		expect($read())->toBe([null, null])
			->and($absent)->toBe([null, null]);

		// A real zero from the new supply remains a valid measurement.
		$transport->resources[$path]['Metrics'] = ['@odata.id' => $path . '/NewMetrics'];
		$transport->resources[$path . '/NewMetrics'] = $transport->resources[$path . '/Metrics'];
		$transport->resources[$path . '/NewMetrics']['OutputPowerWatts']['Reading'] = 222;
		expect($read())->toBe([0.0, 222.0]);
	} finally {
		@unlink($keyFile);
	}
})->with(['cached metrics endpoint' => true, 'metrics link removed at discovery' => false]);

it('retains a confirmed PSU absence unless a successful retry replaces it', function (bool $recovers) {
	[$collector, $transport, $keyFile, $clock] = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';
	$path = '/redfish/v1/Chassis/System.Embedded.1/PowerSubsystem/PowerSupplies/PSU.Slot.';
	$slot = 'System.Embedded.1/psu/PSU.Slot.1';

	try {
		$initial = redfish_poll_fixture($collector, $clock);
		expect($initial[$slot]['psu_input_watts'])->toBe(160.0);
		// The second slot forces rediscovery after the first reports absence.
		$transport->sequence[$path . '2'] = [new HttpResponse(404, [], '{}')];
		$absent = $transport->resources[$path . '1'];
		$absent['Status'] = ['State' => 'Absent'];
		$transport->sequence[$path . '1'] = [new HttpResponse(200, [], json_encode($absent, JSON_THROW_ON_ERROR))];

		if (!$recovers) {
			$transport->resources[$path . '1'] = $absent;
			$transport->sequence[$path . '1'][] = null;
			$transport->sequence[$path . '1'][] = new HttpResponse(503, [], '{}');
		}

		$rows = redfish_poll_fixture($collector, $clock);
		expect($rows[$slot]['presence'])->toBe($recovers ? 'present' : 'absent')
			->and($rows[$slot]['psu_input_watts'])->toBe($recovers ? 160.0 : null)
			->and($rows[$slot]['psu_output_watts'])->toBe($recovers ? 145.0 : null)
			// The failed retry did not see every member, so it stores no count.
			->and($rows['node']['members_absent'] ?? null)->toBe($recovers ? $initial['node']['members_absent'] : null);
	} finally {
		@unlink($keyFile);
	}
})->with(['failed retry' => false, 'successful retry' => true]);

it('preserves a confirmed temperature sensor absence across an incomplete retry', function () {
	[$collector, $transport, $keyFile, $clock] = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';
	$transport->resources = (new FixtureTransport('legacy'))->resources;
	$thermal = '/redfish/v1/Chassis/1/Thermal';
	$sensor  = '1/temperature/02-CPU 1';

	try {
		$initial = redfish_poll_fixture($collector, $clock);
		expect($initial[$sensor]['temperature_celsius'])->toBe(40.0);

		// Thermal reports absence before Power triggers rediscovery. The
		// retry cannot read Thermal, so omitted rows keep their cached values.
		$transport->resources[$thermal]['Temperatures'][1]['Status'] = ['State' => 'Absent'];
		$transport->sequence['/redfish/v1/Chassis/1/Power'] = [new HttpResponse(404, [], '{}')];
		$transport->sequence[$thermal] = [null, null, new HttpResponse(503, [], '{}')];
		$partial = redfish_poll_fixture($collector, $clock);
		$cached  = ($partial[$sensor] ?? []) + $initial[$sensor];
		expect($cached['presence'])->toBe('absent')
			->and($cached['health_code'])->toBeNull()
			->and($partial['node'])->not->toHaveKey('members_absent');

		$transport->resources[$thermal]['Temperatures'][1]['Status'] = ['State' => 'Enabled', 'Health' => 'OK'];
		$transport->resources[$thermal]['Temperatures'][1]['ReadingCelsius'] = 0;
		$recovered = redfish_poll_fixture($collector, $clock);
		expect($recovered[$sensor]['presence'])->toBe('present')
			->and($recovered[$sensor]['temperature_celsius'])->toBe(0.0);
	} finally {
		@unlink($keyFile);
	}
});

it('publishes node power and invalidates watts while the new PSU endpoint is unavailable', function (string $scenario) {
	[$collector, $transport, $keyFile, $clock] = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';
	$chassis = '/redfish/v1/Chassis/System.Embedded.1';
	$path    = $chassis . '/PowerSubsystem/PowerSupplies/PSU.Slot.1';
	$slot    = 'System.Embedded.1/psu/PSU.Slot.1';
	$new     = $path . '/NewMetrics';

	try {
		if ($scenario === 'empty') {
			unset($transport->resources[$path]['Metrics']);
		}

		expect(redfish_poll_fixture($collector, $clock)[$slot]['psu_input_watts'])->toBe($scenario === 'empty' ? null : 160.0);
		$transport->resources[$chassis . '/EnvironmentMetrics']['PowerWatts']['Reading'] = 399;
		$transport->resources[$path]['Metrics'] = ['@odata.id' => $new];

		if ($scenario === 'timeout') {
			$transport->override[$new] = new TransportError(FailureClass::Timeout, 'timed out');
		}

		$rows = redfish_poll_fixture($collector, $clock);
		expect($rows['node']['power_watts'])->toBe(399.0)
			->and($rows[$slot])->toHaveKeys(['psu_input_watts', 'psu_output_watts'])
			->and($rows[$slot]['psu_input_watts'])->toBeNull()
			->and($rows[$slot]['psu_output_watts'])->toBeNull();

		unset($transport->override[$new]);
		$transport->requests = [];
		$transport->resources[$new] = $transport->resources[$path . '/Metrics'];
		$transport->resources[$new]['OutputPowerWatts']['Reading'] = 86;
		expect(redfish_poll_fixture($collector, $clock)[$slot]['psu_output_watts'])->toBe(86.0)
			->and($transport->log())->not->toContain('GET ' . $path . '/Metrics');

		if ($scenario !== 'timeout') {
			// Retrying this endpoint must not require another full discovery.
			expect(array_count_values($transport->log())['GET ' . $new])->toBe(1)
				->and($transport->log())->not->toContain('GET /redfish/v1/Chassis');
		}
	} finally {
		@unlink($keyFile);
	}
})->with(['replacement', 'empty', 'timeout']);

it('lets cached PSU watts age only when the unreadable link matches a previous target', function (int $status, string $plan) {
	[$collector, $transport, $keyFile, $clock] = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';
	$path = '/redfish/v1/Chassis/System.Embedded.1/PowerSubsystem/PowerSupplies/PSU.Slot.1/Metrics';
	$slot = 'System.Embedded.1/psu/PSU.Slot.1';

	try {
		expect(redfish_poll_fixture($collector, $clock)[$slot]['psu_output_watts'])->toBe(145.0);
		if ($plan === 'refresh') {
			$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_discovery WHERE bmc_id = ?'][0]['stale'] = 'on';
		} elseif ($plan === 'missing') {
			unset($GLOBALS['__redfish_db_rows']['FROM plugin_redfish_discovery WHERE bmc_id = ?']);
		}

		$transport->override[$path] = new HttpResponse($status, [], '{');
		$writes = redfish_poll_fixture($collector, $clock)[$slot];
		foreach (['psu_input_watts', 'psu_output_watts'] as $metric) {
			// A null write invalidates a value. No write preserves its original timestamp.
			expect(array_key_exists($metric, $writes))->toBe($plan === 'missing');
			if ($plan === 'missing') {
				expect($writes[$metric])->toBeNull();
			}
		}

		unset($transport->override[$path]);
		expect(redfish_poll_fixture($collector, $clock)[$slot]['psu_output_watts'])->toBe(145.0);
	} finally {
		@unlink($keyFile);
	}
})->with([
	'cached 404' => [404, 'cached'], 'malformed 200' => [200, 'cached'],
	'forced refresh' => [404, 'refresh'], 'no discovery evidence' => [404, 'missing'],
]);

it('omits ambiguous PSU keys regardless of discovery order', function (bool $reverse) {
	[$collector, $transport, $keyFile, $clock] = redfish_fixture_collector();
	$path = '/redfish/v1/Chassis/System.Embedded.1/PowerSubsystem/PowerSupplies';
	$id = str_repeat('X', 60);
	$transport->resources[$path . '/PSU.Slot.1']['Id'] = $id . '1';
	$transport->resources[$path . '/PSU.Slot.2']['Id'] = $id . '2';

	if ($reverse) {
		$transport->resources[$path]['Members'] = array_reverse($transport->resources[$path]['Members']);
	}

	try {
		$rows = redfish_poll_fixture($collector, $clock);
		expect(isset($rows['System.Embedded.1/psu/' . $id]))->toBeFalse()
			->and($rows['node']['power_watts'])->toBe(312.0);
	} finally {
		@unlink($keyFile);
	}
})->with([false, true]);

it('exercises TemplateInstaller query file install, symlink refusal, modified-file refusal, and uninstall', function () {
	$pluginRoot = dirname(__DIR__, 2);
	$cactiTmp   = sys_get_temp_dir() . '/redfish-cacti-tmp-' . getmypid();
	@mkdir($cactiTmp . '/resource/script_server', 0755, true);
	@mkdir($cactiTmp . '/lib', 0755, true);

	file_put_contents($cactiTmp . '/lib/utility.php', "<?php\n");
	file_put_contents(
		$cactiTmp . '/lib/import.php',
		"<?php\nif (!function_exists('import_xml_data')) {\n\tfunction import_xml_data(\$xml, \$preview = false, \$profile = 1) {\n\t\treturn \$GLOBALS['__redfish_import_result'] ?? ['host_template' => [['result' => 'success']]];\n\t}\n}\n"
	);

	$objects   = new CactiObjectRepository(false);
	$installer = new TemplateInstaller($pluginRoot, $cactiTmp, $objects);

	// All object hashes return > 0 so present() is true.
	$GLOBALS['__redfish_db_rows'] = [
		'WHERE hash = ?' => [[1]],
		'FROM snmp_query_graph' => [[1]],
		'FROM data_source_profiles' => [[1]],
	];

	expect($installer->queryFileProblems())->toHaveCount(3)
		->and($installer->install())->toBeTrue()
		->and($installer->queryFileProblems())->toBe([])
		->and($installer->isCurrent())->toBeTrue();

	// Modifying a query file prevents overwrite on reinstall.
	file_put_contents($cactiTmp . '/resource/script_server/redfish_fans.xml', '<custom/>');
	expect($installer->install())->toBeFalse()
		->and($installer->failure())->toContain('was not written by this plugin');

	// Symlink target is refused.
	unlink($cactiTmp . '/resource/script_server/redfish_fans.xml');
	symlink($pluginRoot . '/INFO', $cactiTmp . '/resource/script_server/redfish_fans.xml');
	expect($installer->install())->toBeFalse()
		->and($installer->failure())->toContain('symbolic link');
	unlink($cactiTmp . '/resource/script_server/redfish_fans.xml');

	// Uninstall removes unchanged plugin-written files.
	$installer->uninstall();
	expect(file_exists($cactiTmp . '/resource/script_server/redfish_temperatures.xml'))->toBeFalse();

	// Import failure paths.
	$GLOBALS['__redfish_import_result'] = [];
	expect($installer->install())->toBeFalse()
		->and($installer->failure())->toContain('returned nothing');

	$GLOBALS['__redfish_import_result'] = ['graph_templates' => [['result' => 'fail']]];
	expect($installer->install())->toBeFalse()
		->and($installer->failure())->toContain('failed to import');

	// Cleanup temp files.
	foreach (glob($cactiTmp . '/resource/script_server/*') ?: [] as $f) {
		@unlink($f);
	}
	@unlink($cactiTmp . '/lib/utility.php');
	@unlink($cactiTmp . '/lib/import.php');
	@rmdir($cactiTmp . '/resource/script_server');
	@rmdir($cactiTmp . '/resource');
	@rmdir($cactiTmp . '/lib');
	@rmdir($cactiTmp);
});

it('previews rack labels by site without assigning devices or guessing at typos', function () {
	$GLOBALS['__redfish_db_rows']['FROM host WHERE location !='] = [
		['id' => 10, 'site_id' => 1, 'location' => ' R01 '],
		['id' => 11, 'site_id' => 1, 'location' => 'R01'],
		['id' => 12, 'site_id' => 1, 'location' => 'RO1'],
		['id' => 13, 'site_id' => 2, 'location' => 'R01'],
		['id' => 14, 'site_id' => 2, 'location' => '  '],
	];

	$racks = new RackRepository(false, new FixedClock(1_800_000_000));

	expect($racks->seedCandidates())->toBe([
		['site_id' => 1, 'location' => 'R01', 'host_ids' => [10, 11]],
		['site_id' => 1, 'location' => 'RO1', 'host_ids' => [12]],
		['site_id' => 2, 'location' => 'R01', 'host_ids' => [13]],
	])->and($GLOBALS['__redfish_db_exec'])->toBe([]);
});

it('allows rack names across sites but rejects duplicate names within a site and shared devices', function () {
	$doc = CascProvider::buildDocument([], [], [new Rack(1, 1, 'R01'), new Rack(2, 2, 'R01')]);
	expect(CascProvider::validate($doc))->toBe([]);

	$duplicate = $doc;
	$duplicate['racks'][1]['site_id'] = 1;
	expect(implode("\n", CascProvider::validate($duplicate)))->toContain('duplicate rack');

	$doc['racks'][0]['members'] = [['host_id' => 10]];
	$doc['racks'][1]['members'] = [['host_id' => 10]];
	expect(implode("\n", CascProvider::validate($doc)))->toContain('duplicate host_id 10');
});

it('exercises RackRepository, CredentialRepository, and BmcRepository CRUD and audit methods', function () {
	$clock = new FixedClock(1_800_000_000);
	$racks = new RackRepository(false, $clock);

	$GLOBALS['__redfish_db_rows'] = [
		'FROM plugin_redfish_rack WHERE id = ?' => [['id' => 1, 'site_id' => 2, 'name' => 'R1', 'power_budget_watts' => 4000.0, 'min_coverage_pct' => 80.0, 'notes' => '']],
		'FROM plugin_redfish_rack WHERE site_id = ? AND name = ?' => [['id' => 1, 'site_id' => 2, 'name' => 'R1', 'power_budget_watts' => 4000.0, 'min_coverage_pct' => 80.0, 'notes' => '']],
		'FROM plugin_redfish_rack ORDER BY' => [['id' => 1, 'site_id' => 2, 'name' => 'R1', 'power_budget_watts' => 4000.0, 'min_coverage_pct' => 80.0, 'notes' => '']],
		'FROM plugin_redfish_rack_member WHERE rack_id = ?' => [['host_id' => 10, 'rack_id' => 1, 'bmc_id' => 5, 'unit_position' => 2]],
		'SELECT host_id FROM plugin_redfish_bmc WHERE id = ?' => [['host_id' => 10]],
		'SELECT rack_id FROM plugin_redfish_rack_member' => [[1]],
		'FROM host WHERE location !=' => [['id' => 10, 'site_id' => 2, 'location' => 'RowA']],
	];

	expect($racks->find(0))->toBeNull()
		->and($racks->find(1)?->name)->toBe('R1')
		->and($racks->findByName(2, 'R1')?->id)->toBe(1)
		->and($racks->all())->toHaveCount(1)
		->and($racks->save(new Rack(0, 2, 'R2', 3000.0, 80.0), 1))->toBe(1)
		->and($racks->save(new Rack(1, 2, 'R1', 4500.0, 80.0), 1))->toBe(1)
		->and($racks->assignHost(0, 10, 5, 2, 1))->toBeFalse()
		->and($racks->assignHost(1, 10, 5, 2, 1))->toBeTrue()
		->and($racks->assignHost(1, 99, 5, 2, 1))->toBeFalse()
		->and($racks->assignHost(1, 10, 0, 2, 1))->toBeTrue()
		->and($racks->removeHost(0, 1))->toBeFalse()
		->and($racks->removeHost(10, 1))->toBeTrue()
		->and($racks->removeHosts([]))->toBe(0)
		->and($racks->removeHosts([10, 11]))->toBe(1)
		->and($racks->seedCandidates())->toBe([['site_id' => 2, 'location' => 'RowA', 'host_ids' => [10]]])
		->and($racks->delete(1, 1))->toBeTrue();

	// CredentialRepository CRUD
	$creds = new CredentialRepository(false, $clock);
	$entry = (new Vault(VaultKey::fromBytes(random_bytes(32))))->encrypt(new Secret('pw'), 1, CredentialRepository::PASSWORD);
	$GLOBALS['__redfish_db_rows'] = [
		'FROM plugin_redfish_credential WHERE id = ?' => [['id' => 1, 'name' => 'ro', 'username' => 'mon', 'revision' => 1, 'created_at' => 1, 'updated_at' => 1]],
		'FROM plugin_redfish_credential WHERE name = ?' => [[0]],
		'FROM plugin_redfish_secret WHERE credential_id = ?' => [['nonce' => $entry->nonce, 'ciphertext' => $entry->ciphertext, 'tag' => $entry->tag, 'key_id' => $entry->keyId]],
		'SELECT COUNT(*) FROM plugin_redfish_bmc WHERE credential_id = ?' => [[0]],
	];

	expect($creds->nameTaken('ro', 1))->toBeFalse()
		->and($creds->save(0, 'new', 'mon', 1))->toBe(1)
		->and($creds->save(1, 'ro', 'mon', 1))->toBe(1)
		->and($creds->save(1, 'ro2', 'mon2', 1))->toBe(1)
		->and($creds->storeSecret(1, CredentialRepository::PASSWORD, $entry, 1))->toBeTrue()
		->and($creds->loadSecret(1, CredentialRepository::PASSWORD))->not->toBeNull()
		->and($creds->delete(1, 1))->toBeTrue();

	// BmcRepository CRUD + export + addressTakenBy
	$bmcs = new BmcRepository(false, $clock);
	$bmcRow = ['id' => 1, 'name' => 'srv01', 'address' => '10.0.0.1', 'port' => 443, 'protocols' => 'redfish', 'poller_id' => 1, 'host_id' => 5, 'credential_id' => 1, 'tls_mode' => 'unverified', 'ca_file' => '', 'pin_sha256' => '', 'basic_fallback' => '', 'admin_state' => 'enabled'];
	$GLOBALS['__redfish_db_rows'] = [
		'FROM plugin_redfish_bmc WHERE id = ?' => [$bmcRow],
		'SELECT id FROM plugin_redfish_bmc WHERE address = ?' => [[1]],
		'SELECT id FROM plugin_redfish_bmc WHERE host_id = ?' => [],
		'SELECT id FROM plugin_redfish_bmc WHERE host_id IN' => [['id' => 1]],
		'SELECT host_id FROM plugin_redfish_bmc WHERE credential_id = ?' => [['host_id' => 5]],
		'SELECT COUNT(*) FROM host WHERE id = ?' => [[1]],
		'FROM plugin_redfish_bmc ORDER BY name' => [$bmcRow],
		'FROM plugin_redfish_credential ORDER BY name' => [['id' => 1, 'name' => 'ro', 'username' => 'mon', 'revision' => 1, 'created_at' => 1, 'updated_at' => 1]],
		'FROM plugin_redfish_audit' => [['action' => 'create', 'fields' => 'name', 'user_id' => 1, 'changed_at' => 1]],
	];

	$bmcNew = new Bmc(0, 'srv02', '10.0.0.2', 443, 1, 0, 1, TlsMode::Unverified, '', '', false, AdminState::Enabled);
	$bmcUpd = new Bmc(1, 'srv01-renamed', '10.0.0.1', 443, 1, 5, 1, TlsMode::System, '', '', true, AdminState::Disabled);
	$scopeAll  = new DeviceScope(static fn (int $h): bool => true, static fn (int $h): bool => true);
	$scopeNone = new DeviceScope(static fn (int $h): bool => false, static fn (int $h): bool => true);

	expect($bmcs->save($bmcNew, 1))->toBe(1)
		->and($bmcs->save($bmcUpd, 1))->toBe(1)
		->and($bmcs->import([$bmcNew], 1))->toBeTrue()
		->and($bmcs->mapHost(1, 5, 1))->toBeTrue()
		->and($bmcs->acceptMembers(1, 1))->toBeTrue()
		->and($bmcs->unmapHosts([5]))->toBe(1)
		->and($bmcs->credentialHosts(1))->toBe([5])
		->and($bmcs->hostExists(5))->toBeTrue()
		->and($bmcs->addressTakenBy('10.0.0.1', 443, 0, $scopeAll))->toBe('srv01')
		->and($bmcs->addressTakenBy('10.0.0.1', 443, 0, $scopeNone))->toBe('another BMC')
		->and($bmcs->export($scopeAll))->toHaveCount(1);
});

it('exercises Cli error branches, apply confirmation success, and CascProvider apply/registration', function () {
	$clock    = new FixedClock(1_800_000_000);
	$settings = Settings::fromRow([]);
	$bmcs     = new BmcRepository(false, $clock);
	$creds    = new CredentialRepository(false, $clock);
	$racks    = new RackRepository(false, $clock);

	$cli = new Cli(
		$bmcs,
		$creds,
		$racks,
		new HealthRepository(false),
		new NodeCacheRepository(false),
		FreshnessEvaluator::fromSettings($clock, $settings),
		new MaintWindow(new MaintRepository(false), $clock),
		$settings,
		$clock
	);

	expect($cli->run(['--help'])['exit'])->toBe(0)
		->and($cli->run(['bogus'])['exit'])->toBe(1)
		->and($cli->run(['export', '--format=toml'])['exit'])->toBe(1)
		->and($cli->run(['health', '--format=xml'])['exit'])->toBe(1)
		->and($cli->run(['validate'], '')['exit'])->toBe(1)
		->and($cli->run(['validate', '--file=/nonexistent/casc.yaml'])['exit'])->toBe(1)
		->and($cli->run(['validate', '--format=xml'], '<broken')['exit'])->toBe(1)
		->and($cli->run(['plan'], '')['exit'])->toBe(1);

	// Apply with valid plan hash succeeds cleanly.
	$yaml = "provider: redfish\nschema_version: 1\ncredentials:\n  - name: ro\n    username: monitor\nbmcs:\n  - name: srv1\n    address: 10.0.0.5\n    port: 443\n    poller_id: 1\n    host_id: 0\n    credential_ref: vault:redfish:ro\n    tls_mode: system\n    admin_state: enabled\nracks:\n  - site_id: 1\n    name: RackA\n    power_budget_watts: 3000\n    min_coverage_pct: 80\n";
	$plan = $cli->run(['plan', '--format=yaml'], $yaml);
	expect($plan['exit'])->toBe(0);
	preg_match('/PLAN_HASH=([0-9a-f]{64})/', $plan['stdout'], $m);
	$hash = $m[1] ?? '';

	$applied = $cli->run(['apply', '--format=yaml', '--confirm=' . $hash], $yaml);
	expect($applied['exit'])->toBe(0)
		->and($applied['stdout'])->toContain('Applied ');

	// CascProvider::registration canonical array callbacks.
	$reg    = CascProvider::registration(
		static fn (): BmcRepository => $bmcs,
		static fn (): CredentialRepository => $creds,
		static fn (): RackRepository => $racks
	);
	$parsed = CascProvider::parse($yaml, 'yaml');
	expect($reg['slug'])->toBe('redfish')
		->and($reg['schemaVersion'])->toBe('1.0')
		->and($reg['export']([])['provider'])->toBe('redfish')
		->and($reg['validate']($parsed))->toBe([])
		->and($reg['plan']($parsed, [])['hash'])->toBe($hash)
		->and($reg['apply']($parsed, $hash, ['user_id' => 1])['ok'])->toBeTrue();
});

it('retries a migration when its version could not be saved', function () {
	$GLOBALS['__redfish_db_rows'] = [
		'SELECT value FROM settings WHERE name = ?' => [['1']],
		'FROM information_schema.STATISTICS'       => [[1]],
		'FROM information_schema.COLUMNS'          => [[1]],
	];
	$GLOBALS['__redfish_db_fail'] = ['REPLACE INTO settings'];
	$schema = new Schema(false);

	try {
		expect($schema->migrate(2))->toBeFalse()
			->and(array_column($GLOBALS['__redfish_log'], 'message'))->toContain('ERROR: Could not record schema version 2')
			->and(array_column($GLOBALS['__redfish_log'], 'message'))->not->toContain('NOTE: Schema migrated to version 2');
	} finally {
		$GLOBALS['__redfish_db_fail'] = [];
	}

	$GLOBALS['__redfish_db_exec'] = [];
	expect($schema->migrate(2))->toBeTrue()
		->and(array_column($GLOBALS['__redfish_db_exec'], 'params'))->toContain(['redfish_schema_version', '2'])
		->and(array_column($GLOBALS['__redfish_log'], 'message'))->toContain('NOTE: Schema migrated to version 2');
});

it('exercises Schema full migration v0 through v3 including v2 host_owner deduplication and v3 rack tables', function () {
	if (!function_exists('api_plugin_db_table_create')) {
		function api_plugin_db_table_create($plugin, $table, $data) {
			$GLOBALS['__redfish_created_tables'][] = $table;
		}
	}

	$GLOBALS['__redfish_created_tables'] = [];
	$GLOBALS['__redfish_db_rows']        = [
		'SELECT value FROM settings WHERE name = ?' => [['0']],
		'FROM information_schema.TABLES' => [[1]],
		'FROM information_schema.STATISTICS' => [[1]],
		'FROM information_schema.COLUMNS' => [[1]],
		'SELECT DISTINCT b.id, b.host_id FROM plugin_redfish_bmc' => [
			['id' => 2, 'host_id' => 50],
		],
	];

	$schema = new Schema(false);
	expect($schema->migrate(3))->toBeTrue()
		->and($GLOBALS['__redfish_created_tables'])->toContain('plugin_redfish_bmc', 'plugin_redfish_rack', 'plugin_redfish_rack_member');
});

/**
 * Node readings stored by one run of the Dell fixture, whose second supply
 * is critical, with $fails answering $status once discovery is done.
 *
 * @return array<string, ?float>
 */
function redfish_node_after_cut(string $fails, int $status = 503): array {
	[$collector, $transport] = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';

	if ($fails !== '') {
		$transport->sequence[$fails] = [null, new HttpResponse($status, [], '{}')];
		$GLOBALS['__redfish_db_rows']['SELECT value FROM plugin_redfish_reading WHERE bmc_id = ?'] = [['value' => '2']];
	}

	$GLOBALS['__redfish_db_exec'] = [];
	$collector->run(1, 240, true);
	$node = [];

	foreach ($GLOBALS['__redfish_db_exec'] as $call) {
		if (str_starts_with($call['sql'], 'REPLACE INTO plugin_redfish_reading') && $call['params'][1] === 'node') {
			$node[$call['params'][2]] = $call['params'][3];
		}
	}

	return $node;
}

it('does not store node health or counts from a read that missed a member', function (int $status) {
	// Every resource read after discovery had already read it once.
	[$collector, $transport] = redfish_fixture_collector();
	$collector->run(1, 240, true);
	$reads = array_count_values(array_filter($transport->log(), static fn (string $r): bool => str_starts_with($r, 'GET ')));
	$paths = array_map(static fn (string $r): string => substr($r, 4), array_keys(array_filter($reads, static fn (int $n): bool => $n > 1)));
	$whole = redfish_node_after_cut('');

	expect($whole['health_code'])->toBe(2.0)
		->and($whole)->toHaveKeys(['members_absent', 'members_unknown', 'members_degraded']);

	$cut = 0;

	foreach ($paths as $path) {
		$node = redfish_node_after_cut($path, $status);

		// Unknown is allowed, but never better than the whole read showed.
		expect($node['health_code'] ?? 2.0)->toBe(2.0, $path);

		if (!isset($node['members_degraded'])) {
			$cut++;
			expect($node)->not->toHaveKeys(['members_absent'], $path);
		}
	}

	expect($cut)->toBeGreaterThan(3);
})->with(['the read stops' => 503, 'the read goes on' => 404]);

it('stores the health of a cut read only when it is a warning or worse and no better than before', function (float $seen, ?float $stored, ?float $expected) {
	$obs = new \Somethingwithproof\Redfish\Observation();

	foreach ([['psu1', $seen], ['fan1', 0.0]] as [$key, $code]) {
		$obs->member(new \Somethingwithproof\Redfish\Member($key, 'psu', 'c', $key, 'test'));
		$obs->add(new \Somethingwithproof\Redfish\Reading($key, 'health_code', $code, '', 'test', 'test'));
	}

	$node = \Somethingwithproof\Redfish\Normalizer::node($obs, '', true, $stored);

	expect($node->find('node', 'health_code')?->value)->toBe($expected)
		->and($node->find('node', 'members_degraded'))->toBeNull();
})->with([
	'all well so far'               => [0.0, 0.0, null],
	'a new warning'                 => [1.0, 0.0, 1.0],
	'a warning, nothing known'      => [1.0, null, 1.0],
	'the same warning'              => [1.0, 1.0, 1.0],
	'a warning, critical before'    => [1.0, 2.0, null],
	'critical'                      => [2.0, 0.0, 2.0],
]);

it('keeps the health unknown while a known member is listed but cannot be read', function (HttpResponse $answer, bool $listed) {
	[$collector, $transport, $keyFile, $clock]                                                   = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';
	$supplies = '/redfish/v1/Chassis/System.Embedded.1/PowerSubsystem/PowerSupplies';

	try {
		expect(redfish_poll_fixture($collector, $clock)['node']['health_code'])->toBe(2.0);
		$GLOBALS['__redfish_db_rows']['SELECT value FROM plugin_redfish_reading WHERE bmc_id = ?'] = [['value' => '2']];
		$transport->override[$supplies . '/PSU.Slot.2'] = $answer;

		if (!$listed) {
			$transport->resources[$supplies]['Members'] = [['@odata.id' => $supplies . '/PSU.Slot.1']];
		}

		// The first poll discovers again, and so do the later ones.
		foreach ([1, 2, 3] as $poll) {
			$node = redfish_poll_fixture($collector, $clock)['node'];

			expect($node['health_code'] ?? null)->toBe($listed ? null : 1.0, "poll $poll")
				->and(isset($node['members_degraded']))->toBe(!$listed, "poll $poll");
		}

		// It answers again.
		unset($transport->override[$supplies . '/PSU.Slot.2']);

		if ($listed) {
			expect(redfish_poll_fixture($collector, $clock)['node']['health_code'])->toBe(2.0);
		}
	} finally {
		@unlink($keyFile);
	}
})->with([
	'the supply is missing'  => [new HttpResponse(404, [], '{}'), true],
	'the supply is not JSON' => [new HttpResponse(200, [], 'busy'), true],
	'the supply was removed' => [new HttpResponse(404, [], '{}'), false],
]);

it('stores the health when only the power readings of a supply are missing', function (bool $stops) {
	[$collector, $transport, $keyFile, $clock]                                                   = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';
	$supply  = '/redfish/v1/Chassis/System.Embedded.1/PowerSubsystem/PowerSupplies/PSU.Slot.1';
	$members = '/redfish/v1/Chassis/System.Embedded.1/PowerSubsystem/PowerSupplies';

	try {
		// One healthy supply, so its metrics are the last thing read.
		$transport->resources[$members]['Members'] = [['@odata.id' => $supply]];
		$first = redfish_poll_fixture($collector, $clock)['node'];
		expect($first['health_code'])->toBe(1.0);

		if ($stops) {
			$transport->override[$supply . '/Metrics'] = new HttpResponse(503, [], '{}');
		} else {
			// The link moves, and the new one stops the discovery it causes.
			$transport->resources[$supply]['Metrics'] = ['@odata.id' => $supply . '/NewMetrics'];
			$transport->override[$supply . '/NewMetrics'] = new HttpResponse(503, [], '{}');
		}

		$node = redfish_poll_fixture($collector, $clock)['node'];
		expect($node['health_code'] ?? null)->toBe(1.0)
			->and($node['members_degraded'] ?? null)->toBe($first['members_degraded']);
	} finally {
		@unlink($keyFile);
	}
})->with(['the read stops at them' => true, 'their link moved' => false]);

it('still reads the supplies it knows when their list cannot be read', function (string $path, HttpResponse $answer, string $product) {
	[$collector, $transport, $keyFile, $clock]                                                   = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';

	try {
		redfish_poll_fixture($collector, $clock);
		$transport->override['/redfish/v1/Chassis/System.Embedded.1/PowerSubsystem' . $path] = $answer;
		// A firmware update can change what the service root says.
		$transport->resources['/redfish/v1/']['Product'] = $product;
		// The interval passes, so the next poll discovers again.
		$clock->advance(3600);
		$rows = redfish_poll_fixture($collector, $clock);

		expect($rows['node']['health_code'])->toBe(2.0)
			->and($rows)->toHaveKey('System.Embedded.1/psu/PSU.Slot.2');
	} finally {
		@unlink($keyFile);
	}
})->with([
	'the list is missing'           => ['/PowerSupplies', new HttpResponse(404, [], '{}'), 'same'],
	'the list is empty'             => ['/PowerSupplies', new HttpResponse(200, [], '{}'), 'same'],
	'the list has no members field' => ['/PowerSupplies', new HttpResponse(200, [], '{"Id": "PowerSupplies"}'), 'same'],
	'the subsystem is empty'        => ['', new HttpResponse(200, [], '{}'), 'same'],
	'the firmware changed too'      => ['/PowerSupplies', new HttpResponse(404, [], '{}'), 'updated'],
]);

it('does not store a better health from IPMI when a query that answered before fails', function (string $kind, bool $complete) {
	$client = new IpmiClient(runner: static fn (array $args): array => str_contains(implode(' ', $args), 'Power Supply')
		? ['exit' => 1, 'stdout' => '', 'stderr' => 'command failed']
		: ['exit' => 0, 'stdout' => "Inlet Temp | 01h | ok | 7.1 | 23 degrees C\n", 'stderr' => '']);
	[$collector, $transport, $keyFile] = redfish_fixture_collector(ipmi: $client);
	$transport->override['GET /redfish/v1/'] = new TransportError(FailureClass::ConnectRefused, 'refused');
	$GLOBALS['__redfish_db_rows']['SELECT DISTINCT kind FROM plugin_redfish_member'] = $kind === '' ? [] : [['kind' => $kind]];
	$GLOBALS['__redfish_db_rows']['SELECT value FROM plugin_redfish_reading WHERE bmc_id = ?'] = [['value' => '2']];
	$bmc    = new Bmc(1, 'idrac-01', '192.0.2.10', 443, 1, 10, 1, TlsMode::System, '', '', true, AdminState::Enabled, true);

	try {
		$GLOBALS['__redfish_db_exec'] = [];
		$collector->collect($bmc, new BmcHealth(1));
		$calls  = $GLOBALS['__redfish_db_exec'];
		$health = array_filter($calls, static fn (array $c): bool => str_starts_with($c['sql'], 'REPLACE INTO plugin_redfish_reading') && $c['params'][1] === 'node' && $c['params'][2] === 'health_code');
		$sweep  = array_filter($calls, static fn (array $c): bool => str_contains($c['sql'], "SET presence = 'gone'"));

		expect(count($health))->toBe($complete ? 1 : 0)
			->and(count($sweep))->toBe($complete ? 1 : 0);
	} finally {
		@unlink($keyFile);
	}
})->with([
	'supplies seen before'       => ['psu', false],
	'the BMC never had supplies' => ['', true],
	'only fans seen before'      => ['fan', true],
]);

it('discovers a BMC again when a trigger is met, and not before', function (int $seconds, int $failures, string $product, bool $expected) {
	[$collector, $transport, $keyFile, $clock]                                                   = redfish_fixture_collector();
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_bmc WHERE poller_id = ?'][0]['protocols'] = 'redfish';

	try {
		redfish_poll_fixture($collector, $clock);
		// The first poll already moved the clock on by 300 seconds.
		$clock->advance($seconds - 300);
		$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_health WHERE bmc_id = ?'][0]['failures'] = $failures;

		if ($product !== '') {
			$transport->resources['/redfish/v1/']['Product'] = $product;
		}

		redfish_poll_fixture($collector, $clock);
		$plans = array_filter($GLOBALS['__redfish_db_exec'], static fn (array $call): bool => str_starts_with($call['sql'], 'REPLACE INTO plugin_redfish_discovery'));

		expect(count($plans))->toBe($expected ? 1 : 0);
	} finally {
		@unlink($keyFile);
	}
})->with([
	'one second before the interval' => [3599, 0, '', false],
	'the interval has passed'        => [3600, 0, '', true],
	'two failures in a row'          => [300, 2, '', false],
	'three failures in a row'        => [300, 3, '', true],
	'the service root changed'       => [300, 0, 'Another product', true],
]);
