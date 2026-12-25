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

namespace Somethingwithproof\Redfish;

/**
 * Discovery and capability probing (REQ-DISC-001, REQ-DISC-002, ADR 0013).
 *
 * Starts at the service root, enumerates Chassis members, and for each
 * reading picks a source in this order: the subsystem model
 * (EnvironmentMetrics, ThermalSubsystem, PowerSubsystem) first, then the
 * legacy Power and Thermal resources, reading by reading, so a BMC that
 * has new power metrics but only legacy fans gets both. The Sensors
 * collection is not walked in this release (docs/PLAN.md).
 *
 * Only links that are paths on this BMC are followed; others are counted
 * in linksRefused and ignored (REQ-RF-005).
 */
final class Discoverer {
	/**
	 * Max chassis constant.
	 */
	public const MAX_CHASSIS = 16;
	/**
	 * Max fans constant.
	 */
	public const MAX_FANS    = 64;
	/**
	 * Max psus constant.
	 */
	public const MAX_PSUS    = 32;

	/**
	 * Readings that come with members, which have a health of their own.
	 */
	private const MEMBER_USES = ['temperatures', 'fans', 'psus'];

	/**
	 * Links refused property.
	 */
	private int $linksRefused = 0;

	/**
	 * Linked resources that did not give a usable answer in this discovery.
	 *
	 * @var list<string>
	 */
	private array $unreadable = [];

	/**
	 * Initialize a new Discoverer instance.
	 *
	 * @param RedfishClient $client
	 * @param Endpoint $endpoint
	 */
	public function __construct(private readonly RedfishClient $client, private readonly Endpoint $endpoint) {
	}

	/**
	 * The session collection the service root names, or '' when it names
	 * none. A link elsewhere is refused.
	 *
	 * @param array<string, mixed> $root
	 */
	public function sessionsPath(array $root): string {
		return $this->follow(Link::of($root, 'Links', 'Sessions')) ?? '';
	}

	/**
	 * A member the $previous plan had, that is still linked but cannot be
	 * read now, stays in the plan: it failed, it was not removed.
	 *
	 * @param array<string, mixed> $root the service root, already read
	 * @throws ClientError
	 */
	public function discover(array $root, ?DiscoveryPlan $previous = null): DiscoveryPlan {
		$this->linksRefused = 0;
		$this->unreadable   = [];
		$family = ServiceRoot::family($root);
		$path   = $this->follow(Link::of($root, 'Chassis'));

		if ($path === null) {
			throw new ClientError(FailureClass::NoChassis);
		}

		$chassis = [];
		$targets = [];

		foreach ($this->members($path, $this->client->get($path), self::MAX_CHASSIS) as $chassisPath) {
			$resource = $this->client->get($chassisPath);
			$id       = is_string($resource['Id'] ?? null) ? $resource['Id'] : '';

			if ($id === '' || Member::key($id, 'chassis', $id) === null) {
				continue;
			}

			$links   = is_array($resource['Links'] ?? null) ? $resource['Links'] : [];
			$systems = is_array($links['ComputerSystems'] ?? null) && $links['ComputerSystems'] !== [];
			$found   = $this->chassis($resource, $id);

			$chassis[] = ['id' => $id, 'path' => $chassisPath, 'systems' => $systems, 'power' => $found['power']];

			if ($found['targets'] !== []) {
				array_push($targets, ...$found['targets']);
			}
		}

		if ($chassis === []) {
			throw new ClientError(FailureClass::NoChassis);
		}

		if ($previous !== null) {
			$targets = $this->keepUnreadable($previous->targets, $targets);
		}

		// The node value comes from the chassis that holds a computer system
		// and reports power, lowest Id first; with none it is U.
		$primary    = '';
		$candidates = array_filter($chassis, static fn (array $c): bool => $c['systems'] && $c['power']);
		usort($candidates, static fn (array $a, array $b): int => strnatcmp($a['id'], $b['id']));

		if ($candidates !== []) {
			$primary = $candidates[0]['id'];
		}

		return new DiscoveryPlan(
			fingerprint: ServiceRoot::fingerprint($root),
			redfishVersion: ServiceRoot::text($root, 'RedfishVersion'),
			vendor: ServiceRoot::text($root, 'Vendor'),
			product: ServiceRoot::text($root, 'Product'),
			family: $family,
			features: ServiceRoot::features($root),
			sessionsPath: $this->sessionsPath($root),
			chassis: array_map(static fn (array $c): array => ['id' => $c['id'], 'path' => $c['path'], 'systems' => $c['systems']], $chassis),
			primaryChassis: $primary,
			targets: $targets,
			linksRefused: $this->linksRefused,
		);
	}

	/**
	 * Links refused.
	 *
	 * @return int
	 */
	public function linksRefused(): int {
		return $this->linksRefused;
	}

	/**
	 * @param array<string, mixed> $chassis
	 * @return array{targets: list<Target>, power: bool}
	 * @throws ClientError
	 */
	private function chassis(array $chassis, string $id): array {
		$targets = [];
		$have    = ['power' => false, 'ambient' => false, 'summary' => false, 'temperatures' => false, 'fans' => false, 'psus' => false];

		// EnvironmentMetrics: chassis power, and ambient when defined.
		$env = $this->optional($this->follow(Link::of($chassis, 'EnvironmentMetrics')));

		if ($env !== null) {
			$uses = [];

			if (is_array($env[1]['PowerWatts'] ?? null)) {
				$uses[] = 'power';
			}

			if (is_array($env[1]['AmbientTemperatureCelsius'] ?? null)) {
				$uses[] = 'ambient';
			}

			if ($uses !== []) {
				$targets[] = $this->target(Target::ENVIRONMENT, $env, $id, uses: $uses);
				$have      = array_merge($have, array_fill_keys($uses, true));
			}
		}

		$thermal = $this->optional($this->follow(Link::of($chassis, 'ThermalSubsystem')));

		if ($thermal !== null) {
			$metrics = $this->optional($this->follow(Link::of($thermal[1], 'ThermalMetrics')));

			if ($metrics !== null) {
				$uses    = [];
				$summary = is_array($metrics[1]['TemperatureSummaryCelsius'] ?? null) ? $metrics[1]['TemperatureSummaryCelsius'] : [];

				if (is_array($summary['Intake'] ?? null)) {
					$uses[] = 'summary';
				}

				if (!$have['ambient'] && is_array($summary['Ambient'] ?? null)) {
					$uses[]          = 'ambient';
					$have['ambient'] = true;
				}

				if (is_array($metrics[1]['TemperatureReadingsCelsius'] ?? null) && $metrics[1]['TemperatureReadingsCelsius'] !== []) {
					$uses[]               = 'temperatures';
					$have['temperatures'] = true;
				}

				if ($uses !== []) {
					$targets[] = $this->target(Target::THERMAL_METRICS, $metrics, $id, uses: $uses);
				}
			}

			$fans = $this->optional($this->follow(Link::of($thermal[1], 'Fans')));

			if ($fans !== null && !is_array($fans[1]['Members'] ?? null)) {
				$this->unreadable[] = $fans[0];
			}

			foreach (!is_array($fans[1]['Members'] ?? null) ? [] : $this->members($fans[0], $fans[1], self::MAX_FANS) as $fanPath) {
				$fan = $this->optional($fanPath);

				if ($fan === null || !is_string($fan[1]['Id'] ?? null) || $fan[1]['Id'] === '') {
					$this->unreadable[] = $fanPath;

					continue;
				}

				$targets[]    = $this->target(Target::FAN, $fan, $id, $fan[1]['Id'], $this->fanUnit($fan[1]['SpeedPercent'] ?? null), $this->fanUnit($fan[1]['SecondarySpeedPercent'] ?? null), ['fans']);
				$have['fans'] = true;
			}
		}

		$power = $this->optional($this->follow(Link::of($chassis, 'PowerSubsystem')));

		if ($power !== null) {
			$supplies = $this->optional($this->follow(Link::of($power[1], 'PowerSupplies')));

			if ($supplies !== null && !is_array($supplies[1]['Members'] ?? null)) {
				$this->unreadable[] = $supplies[0];
			}

			foreach (!is_array($supplies[1]['Members'] ?? null) ? [] : $this->members($supplies[0], $supplies[1], self::MAX_PSUS) as $psuPath) {
				$psu = $this->optional($psuPath);

				if ($psu === null || !is_string($psu[1]['Id'] ?? null) || $psu[1]['Id'] === '') {
					$this->unreadable[] = $psuPath;

					continue;
				}

				// Without a live link the supply itself reports unknown watts.
				// Distinguish that from an advertised but unreadable resource.
				$absent       = Normalizer::status($psu[1]['Status'] ?? null)['absent'];
				$metricsPath  = $absent ? null : $this->follow(Link::of($psu[1], 'Metrics'));
				$uses         = $metricsPath === null ? ['psus', 'psu_watts'] : ['psus'];
				$targets[]    = $this->target(Target::PSU, $psu, $id, $psu[1]['Id'], uses: $uses);
				$have['psus'] = true;
				$metrics      = $this->optional($metricsPath);

				if ($metrics !== null) {
					$targets[] = $this->target(Target::PSU_METRICS, $metrics, $id, $psu[1]['Id'], uses: ['psus']);
				} elseif ($metricsPath !== null) {
					// A newly inserted supply can advertise Metrics before it
					// answers. Retry only this path on subsequent polls.
					$targets[] = new Target(Target::PSU_METRICS, $metricsPath, '', 'PowerSupplyMetrics', $id, $psu[1]['Id'], uses: ['psu_watts']);
				}
			}
		}

		// Legacy resources supply only what the subsystem model did not.
		$legacyThermal = array_values(array_filter(['temperatures', 'fans'], static fn (string $r): bool => !$have[$r]));
		$legacyPower   = array_values(array_filter(['power', 'psus'], static fn (string $r): bool => !$have[$r]));

		if ($legacyThermal !== []) {
			$resource = $this->optional($this->follow(Link::of($chassis, 'Thermal')));

			if ($resource !== null) {
				$targets[] = $this->target(Target::LEGACY_THERMAL, $resource, $id, uses: $legacyThermal);
			}
		}

		if ($legacyPower !== []) {
			$resource = $this->optional($this->follow(Link::of($chassis, 'Power')));

			if ($resource !== null) {
				$targets[] = $this->target(Target::LEGACY_POWER, $resource, $id, uses: $legacyPower);
				$have['power'] = $have['power'] || in_array('power', $legacyPower, true);
			}
		}

		return ['targets' => $targets, 'power' => $have['power']];
	}

	/**
	 * Add the targets of the last plan that hold members and are at or below
	 * a resource that could not be read. They replace a legacy resource read
	 * in their place, which may not have those members.
	 *
	 * @param list<Target> $before
	 * @param list<Target> $now
	 * @return list<Target>
	 */
	private function keepUnreadable(array $before, array $now): array {
		$legacy = [Target::LEGACY_THERMAL, Target::LEGACY_POWER];
		$kept   = [];

		foreach ($before as $target) {
			$holds = array_filter(self::MEMBER_USES, $target->supplies(...)) !== [] && $target->kind !== Target::PSU_METRICS;
			$below = array_filter($this->unreadable, static fn (string $path): bool => str_starts_with(rtrim($target->path, '/') . '/', rtrim($path, '/') . '/'));
			$found = array_filter($now, static fn (Target $t): bool => $t->path === $target->path
				|| ($t->chassis === $target->chassis && $t->kind === $target->kind && $t->member === $target->member));

			if ($holds && $below !== [] && $found === []) {
				$kept[] = $target;
			}
		}

		$out = [];

		foreach ($now as $target) {
			$uses = $target->uses;

			foreach (in_array($target->kind, $legacy, true) ? $kept : [] as $known) {
				if ($known->chassis === $target->chassis) {
					$uses = array_values(array_diff($uses, array_intersect(self::MEMBER_USES, $known->uses)));
				}
			}

			if ($uses === $target->uses) {
				$out[] = $target;
			} elseif ($uses !== []) {
				$out[] = new Target($target->kind, $target->path, $target->id, $target->type, $target->chassis, $target->member, $target->unit, $target->secondaryUnit, $uses);
			}
		}

		return [...$out, ...$kept];
	}

	/**
	 * The unit of the sensor a fan excerpt references, read once here and
	 * cached in the plan. '' when the excerpt names no sensor.
	 *
	 * @throws ClientError
	 */
	private function fanUnit(mixed $excerpt): string {
		if (!is_array($excerpt) || !array_key_exists('DataSourceUri', $excerpt)) {
			return '';
		}

		$sensor = $this->optional($this->follow($excerpt['DataSourceUri']));

		return $sensor === null ? 'unknown' : Normalizer::sensorUnit($sensor[1]);
	}

	/**
	 * @param array{0: string, 1: array<string, mixed>} $resource
	 * @param list<string>                              $uses
	 */
	private function target(string $kind, array $resource, string $chassis, string $member = '', string $unit = '', string $secondaryUnit = '', array $uses = []): Target {
		return new Target($kind, $resource[0], is_string($resource[1]['Id'] ?? null) ? $resource[1]['Id'] : '', ServiceRoot::type($resource[1]), $chassis, $member, $unit, $secondaryUnit, $uses);
	}

	/**
	 * A resource that may be missing: a 404 or an unreadable body reads as
	 * absent. Any other failure, such as a timeout or throttling, ends
	 * discovery, so a slow BMC is not taken for one without resources.
	 *
	 * @return ?array{0: string, 1: array<string, mixed>}
	 * @throws ClientError
	 */
	private function optional(?string $path): ?array {
		if ($path === null) {
			return null;
		}

		try {
			$resource = $this->client->get($path);

			// {} says nothing about what the BMC has.
			if ($resource === []) {
				$this->unreadable[] = $path;

				return null;
			}

			return [$path, $resource];
		} catch (ClientError $e) {
			if (in_array($e->class, [FailureClass::NotFound, FailureClass::Malformed, FailureClass::JsonDepth, FailureClass::UnexpectedStatus, FailureClass::RedirectRefused], true)) {
				$this->unreadable[] = $path;

				return null;
			}

			throw $e;
		}
	}

	/**
	 * Read every page within the request budget. Reject an incomplete collection before publishing inventory.
	 *
	 * @param array<string, mixed> $collection
	 * @return list<string>
	 */
	private function members(string $collectionPath, array $collection, int $limit): array {
		$members = [];
		$pages = [$collectionPath => true];
		while (true) {
			if (!is_array($collection['Members'] ?? null)) {
				throw new ClientError(FailureClass::Malformed);
			}
			foreach ($collection['Members'] as $member) {
				$path = is_array($member) ? $this->follow($member['@odata.id'] ?? null) : null;
				if ($path !== null) {
					$members[$path] = true;
				}
				if (count($members) > $limit) {
					throw new ClientError(FailureClass::TooLarge);
				}
			}
			$next = $collection['Members@odata.nextLink'] ?? null;
			if ($next === null) {
				return array_keys($members);
			}
			if (!is_string($next) || str_contains($next, '#')) {
				throw new ClientError(FailureClass::Malformed);
			}

			[$base, $query] = array_pad(explode('?', $next, 2), 2, null);
			$base = $base === '' ? $collectionPath : $this->follow($base);
			if ($base === null || rtrim($base, '/') !== rtrim($collectionPath, '/') || $query === null) {
				throw new ClientError(FailureClass::UrlRefused);
			}
			$page = $this->client->guard()->collectionPage($base, $query);
			if ($page === null || isset($pages[$page])) {
				throw new ClientError(FailureClass::Malformed);
			}
			$pages[$page] = true;
			$collection = $this->client->get($page);
		}
	}

	/**
	 * Follow.
	 *
	 * @param mixed $link
	 * @return string|null
	 */
	private function follow(mixed $link): ?string {
		if ($link === null) {
			return null;
		}

		$path = Link::path($link, $this->endpoint);

		if ($path === null) {
			$this->linksRefused++;
		}

		return $path;
	}
}
