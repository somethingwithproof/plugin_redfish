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

use Somethingwithproof\Redfish\FixedClock;
use Somethingwithproof\Redfish\FreshnessEvaluator;
use Somethingwithproof\Redfish\Member;
use Somethingwithproof\Redfish\NodeCache;
use Somethingwithproof\Redfish\Rack;
use Somethingwithproof\Redfish\RackPowerSummary;

function redfish_rack_node_cache(int $bmcId, ?float $watts, int $observedAt): NodeCache {
	$readings = [];

	if ($watts !== null) {
		$readings[Member::NODE]['power_watts'] = ['value' => $watts, 'unit' => 'W', 'observed_at' => $observedAt];
	}

	return new NodeCache($bmcId, $observedAt - 600, $observedAt, [], $readings);
}

it('validates Rack::fromRow bounds and optional power budget', function () {
	$rack = Rack::fromRow(['id' => '5', 'site_id' => '2', 'name' => 'RowA-R01', 'power_budget_watts' => '5000', 'min_coverage_pct' => '75', 'notes' => 'Primary row']);

	expect($rack)->not->toBeNull()
		->and($rack->id)->toBe(5)
		->and($rack->siteId)->toBe(2)
		->and($rack->powerBudgetWatts)->toBe(5000.0)
		->and($rack->minCoveragePct)->toBe(75.0)
		->and(Rack::fromRow(['id' => '0', 'name' => 'bad']))->toBeNull()
		->and(Rack::fromRow(['id' => '1', 'name' => '']))->toBeNull()
		->and(Rack::fromRow(['id' => '1', 'name' => 'no-budget', 'power_budget_watts' => null])?->powerBudgetWatts)->toBeNull();
});

it('reports partial watts and utilization at the coverage floor without claiming headroom', function () {
	$now       = 1_800_000_000;
	$freshness = new FreshnessEvaluator(new FixedClock($now), 300, 2, 4);
	$rack      = new Rack(1, 1, 'Rack-A1', 2000.0, 75.0);

	$summary = RackPowerSummary::compute($rack, [
		redfish_rack_node_cache(1, 450.0, $now - 60),
		redfish_rack_node_cache(2, 550.0, $now - 120),
		redfish_rack_node_cache(3, 600.0, $now - 90),
		redfish_rack_node_cache(4, null, $now - 60),
	], $freshness);

	expect($summary->membersTotal)->toBe(4)
		->and($summary->membersReporting)->toBe(3)
		->and($summary->coveragePct)->toBe(75.0)
		->and($summary->powerWatts)->toBe(1600.0)
		->and($summary->utilizationPct)->toBe(80.0)
		->and($summary->headroomWatts)->toBeNull()
		->and($summary->toArray()['headroom_watts'])->toBeNull()
		->and($summary->formatThold())->toBe('power_watts:1600 power_budget_watts:2000 utilization_pct:80 headroom_watts:U members_total:4 members_reporting:3 coverage_pct:75');
});

it('withholds headroom above the floor until the stale member reports again', function () {
	$now       = 1_800_000_000;
	$freshness = new FreshnessEvaluator(new FixedClock($now), 300, 2, 4);
	$rack      = new Rack(1, 1, 'Rack-A1', 1000.0, 60.0);
	$members   = [
		redfish_rack_node_cache(1, 400.0, $now),
		redfish_rack_node_cache(2, 450.0, $now),
		redfish_rack_node_cache(3, 200.0, $now - 1201),
	];

	$partial = RackPowerSummary::compute($rack, $members, $freshness);

	expect($partial->powerWatts)->toBe(850.0)
		->and($partial->coveragePct)->toBe(66.67)
		->and($partial->formatThold())->toContain('headroom_watts:U');

	$members[2] = redfish_rack_node_cache(3, 200.0, $now);
	$complete   = RackPowerSummary::compute($rack, $members, $freshness);

	expect($complete->powerWatts)->toBe(1050.0)
		->and($complete->toArray()['headroom_watts'])->toBe(-50.0)
		->and($complete->formatThold())->toContain('headroom_watts:-50');
});

it('returns U for power_watts and headroom when coverage drops below the configured floor or readings are stale', function () {
	$now       = 1_800_000_000;
	$freshness = new FreshnessEvaluator(new FixedClock($now), 300, 2, 4);
	$rack      = new Rack(2, 1, 'Rack-B2', 3000.0, 80.0);

	$summary = RackPowerSummary::compute($rack, [
		redfish_rack_node_cache(1, 500.0, $now - 60),
		// Stale reading (> 4 * 300 = 1200s old) must not count as reporting.
		redfish_rack_node_cache(2, 500.0, $now - 2000),
		null,
	], $freshness);

	expect($summary->membersTotal)->toBe(3)
		->and($summary->membersReporting)->toBe(1)
		->and($summary->coveragePct)->toBe(33.33)
		->and($summary->powerWatts)->toBeNull()
		->and($summary->utilizationPct)->toBeNull()
		->and($summary->headroomWatts)->toBeNull()
		->and($summary->formatThold())->toContain('power_watts:U')
		->and($summary->formatThold())->toContain('headroom_watts:U');
});

it('omits headroom and utilization when no rack power budget is configured', function () {
	$now       = 1_800_000_000;
	$freshness = new FreshnessEvaluator(new FixedClock($now), 300, 2, 4);
	$rack      = new Rack(3, 1, 'Rack-C3', null, 50.0);

	$summary = RackPowerSummary::compute($rack, [
		redfish_rack_node_cache(1, 320.5, $now - 30),
	], $freshness);

	expect($summary->powerWatts)->toBe(320.5)
		->and($summary->powerBudgetWatts)->toBeNull()
		->and($summary->utilizationPct)->toBeNull()
		->and($summary->headroomWatts)->toBeNull()
		->and($summary->toArray()['over_budget'])->toBeFalse();
});

it('compares coverage floor before rounding so 2/3 fails a 66.67% floor', function () {
	$now       = 1_800_000_000;
	$freshness = new FreshnessEvaluator(new FixedClock($now), 300, 2, 4);
	$rack      = new Rack(4, 1, 'Rack-D4', 1500.0, 66.67);

	$summary = RackPowerSummary::compute($rack, [
		redfish_rack_node_cache(1, 300.0, $now - 30),
		redfish_rack_node_cache(2, 400.0, $now - 30),
		null,
	], $freshness);

	expect($summary->coveragePct)->toBe(66.67)
		->and($summary->powerWatts)->toBeNull()
		->and($summary->utilizationPct)->toBeNull()
		->and($summary->headroomWatts)->toBeNull();
});

it('falls back to host cache when a rack member references a deleted BMC id', function () {
	$now       = 1_800_000_000;
	$clock     = new FixedClock($now);
	$freshness = new FreshnessEvaluator($clock, 300, 2, 4);

	$GLOBALS['__redfish_db_rows'] = [
		'FROM plugin_redfish_rack WHERE id = ?' => [['id' => 1, 'site_id' => 1, 'name' => 'Rack-Fallback', 'power_budget_watts' => 1000.0, 'min_coverage_pct' => 80.0, 'notes' => '']],
		'FROM plugin_redfish_rack_member WHERE rack_id = ?' => [['host_id' => 10, 'rack_id' => 1, 'bmc_id' => 999, 'unit_position' => 1]],
		'WHERE b.id = ?' => [],
		'WHERE b.host_id = ?' => [['id' => 55, 'created_at' => $now - 600, 'last_success' => $now - 30]],
		'FROM plugin_redfish_member WHERE bmc_id = ?' => [],
		'FROM plugin_redfish_reading WHERE bmc_id = ?' => [['member_key' => Member::NODE, 'metric' => 'power_watts', 'value' => 420.0, 'unit' => 'W', 'observed_at' => $now - 30]],
	];

	$script  = new \Somethingwithproof\Redfish\RackSummaryScript(new \Somethingwithproof\Redfish\RackRepository(false, $clock), new \Somethingwithproof\Redfish\NodeCacheRepository(false), $freshness);
	$summary = $script->summaryFor(1);

	expect($summary)->not->toBeNull()
		->and($summary->powerWatts)->toBe(420.0)
		->and($summary->membersReporting)->toBe(1);
});

function redfish_rack_move_fixture(int $now): void {
	$rack = ['id' => 1, 'site_id' => 1, 'name' => 'Rack-Move', 'power_budget_watts' => 1000.0, 'min_coverage_pct' => 50.0, 'notes' => ''];
	$GLOBALS['__redfish_db_rows'] = [
		'FROM plugin_redfish_rack ORDER BY site_id, name' => [$rack],
		'FROM plugin_redfish_rack WHERE id = ?' => [$rack],
		'FROM plugin_redfish_rack_member WHERE rack_id = ?' => [
			['host_id' => 10, 'rack_id' => 1, 'bmc_id' => 55, 'unit_position' => 1],
			['host_id' => 11, 'rack_id' => 1, 'bmc_id' => 0, 'unit_position' => 2],
		],
		'WHERE b.host_id = ?' => [['id' => 55, 'created_at' => $now - 600, 'last_success' => $now - 30]],
		'FROM plugin_redfish_reading WHERE bmc_id = ?' => [['member_key' => Member::NODE, 'metric' => 'power_watts', 'value' => 420.0, 'unit' => 'W', 'observed_at' => $now - 30]],
	];
}

it('counts a controller only once if it moves between member reads', function () {
	$now   = 1_800_000_000;
	$clock = new FixedClock($now);

	redfish_rack_move_fixture($now);

	$script = new \Somethingwithproof\Redfish\RackSummaryScript(
		new \Somethingwithproof\Redfish\RackRepository(false, $clock),
		new \Somethingwithproof\Redfish\NodeCacheRepository(false),
		new FreshnessEvaluator($clock, 300, 2, 4),
	);

	expect($script->answer(1))->toBe('power_watts:420 power_budget_watts:1000 utilization_pct:42 headroom_watts:U members_total:2 members_reporting:1 coverage_pct:50');
});

it('uses the first reporting snapshot when a controller moves mid-rollup', function () {
	$now       = 1_800_000_000;
	$freshness = new FreshnessEvaluator(new FixedClock($now), 300, 2, 4);
	$rack      = new Rack(1, 1, 'Moved', 1000.0, 50.0);
	$fresh     = redfish_rack_node_cache(55, 420.0, $now);

	foreach ([redfish_rack_node_cache(55, 310.0, $now - 1201), redfish_rack_node_cache(55, null, $now), $fresh] as $first) {
		$summary = RackPowerSummary::compute($rack, [$first, $fresh], $freshness);

		expect($summary->powerWatts)->toBe(420.0)
			->and($summary->coveragePct)->toBe(50.0)
			->and($summary->headroomWatts)->toBeNull();
	}
});

it('keeps partial rack totals from certifying budget compliance in Doctor', function () {
	redfish_rack_move_fixture(time());

	$check   = static fn (): array => array_column(redfish_doctor_register_checks(), null, 'id')['redfish.rack_power'];
	$partial = $check();
	expect($partial['status'])->toBe('warn')
		->and($partial['message'])->toContain('1 of 2', 'cannot verify');

	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_reading WHERE bmc_id = ?'][0]['value'] = 1100.0;
	expect($check()['message'])->toContain('exceeds budget');

	array_pop($GLOBALS['__redfish_db_rows']['FROM plugin_redfish_rack_member WHERE rack_id = ?']);
	$GLOBALS['__redfish_db_rows']['FROM plugin_redfish_reading WHERE bmc_id = ?'][0]['value'] = 420.0;
	expect($check()['status'])->toBe('ok');
});
