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
 * Reads the cache of the BMC mapped to a Cacti device, for the script
 * server. Three prepared reads per device; the callers keep the result for
 * a short time, because the script server asks for one value at a time.
 */
final class NodeCacheRepository {
	/**
	 * Initialize a new NodeCacheRepository instance.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * Keep an explicit rack assignment until the controller is deleted.
	 *
	 * @param int $hostId
	 * @param int $assignedBmcId Optional controller recorded at rack assignment.
	 * @return NodeCache|null
	 */
	public function forHost(int $hostId, int $assignedBmcId = 0): ?NodeCache {
		if ($hostId <= 0) {
			return null;
		}

		return $this->load('b.host_id = ?', $hostId, $assignedBmcId);
	}

	/**
	 * For bmc.
	 *
	 * @param int $bmcId
	 * @return NodeCache|null
	 */
	public function forBmc(int $bmcId): ?NodeCache {
		return $bmcId > 0 ? $this->load('b.id = ?', $bmcId) : null;
	}

	/**
	 * Members the cache holds for a BMC, by kind, for the provisioning plan,
	 * and under 'missing' the fans and supplies that were present and are not
	 * now, which count as failed until they are accepted.
	 *
	 * @return array<string, int>
	 */
	public function memberCounts(int $bmcId): array {
		$counts = [];

		foreach ($this->forBmc($bmcId)->members ?? [] as $member) {
			$counts[$member['kind']] = ($counts[$member['kind']] ?? 0) + 1;

			if (NodeCache::missing($member)) {
				$counts['missing'] = ($counts['missing'] ?? 0) + 1;
			}
		}

		return $counts;
	}

	/**
	 * @param 'b.host_id = ?'|'b.id = ?' $where
	 * @param int $assignedBmcId
	 */
	private function load(string $where, int $id, int $assignedBmcId = 0): ?NodeCache {
		// The three reads share one snapshot (InnoDB's default repeatable
		// read), so a collection committing in between cannot pair new
		// members with old readings. Inside a caller's transaction PDO
		// refuses a second one; the reads then share the caller's.
		try {
			$snapshot = db_begin_transaction($this->connection);
		} catch (\PDOException) {
			$snapshot = false;
		}

		try {
			return $this->read($where, $id, $assignedBmcId);
		} finally {
			if ($snapshot) {
				db_commit_transaction($this->connection);
			}
		}
	}

	/**
	 * Read.
	 *
	 * @param string $where
	 * @param int $id
	 * @param int $assignedBmcId
	 * @return NodeCache|null
	 */
	private function read(string $where, int $id, int $assignedBmcId): ?NodeCache {
		$params = [$id];

		if ($assignedBmcId > 0) {
			// Resolve ownership and the deleted-controller fallback in the same snapshot.
			$where   .= ' AND (b.id = ? OR NOT EXISTS (SELECT 1 FROM plugin_redfish_bmc WHERE id = ?))';
			$params[] = $assignedBmcId;
			$params[] = $assignedBmcId;
		}

		$row = db_fetch_row_prepared("SELECT b.id, b.created_at, COALESCE(h.last_success, 0) AS last_success FROM plugin_redfish_bmc AS b LEFT JOIN plugin_redfish_health AS h ON h.bmc_id = b.id WHERE $where ORDER BY b.id LIMIT 1", $params, true, $this->connection);

		if (!is_array($row) || Row::int($row, 'id', 0, 1) === 0) {
			return null;
		}

		$bmcId   = Row::int($row, 'id', 0, 1);
		$members = [];

		foreach (Row::rows(db_fetch_assoc_prepared('SELECT member_key, kind, name, chassis_id, presence, expected FROM plugin_redfish_member WHERE bmc_id = ?', [$bmcId], true, $this->connection)) as $m) {
			$members[] = ['key' => Row::string($m, 'member_key'), 'kind' => Row::string($m, 'kind'), 'name' => Row::string($m, 'name'), 'chassis' => Row::string($m, 'chassis_id'), 'presence' => Row::string($m, 'presence'), 'expected' => Row::string($m, 'expected') === 'on'];
		}

		$readings = [];

		foreach (Row::rows(db_fetch_assoc_prepared('SELECT member_key, metric, value, unit, observed_at, rule FROM plugin_redfish_reading WHERE bmc_id = ?', [$bmcId], true, $this->connection)) as $r) {
			$reading = ['value' => Row::float($r, 'value'), 'unit' => Row::string($r, 'unit'), 'observed_at' => Row::int($r, 'observed_at', 0, 0)];
			$metric  = Row::string($r, 'metric');

			if ($metric === 'health_code') {
				$reading['rule'] = Row::string($r, 'rule');
			}

			$readings[Row::string($r, 'member_key')][$metric] = $reading;
		}

		return new NodeCache($bmcId, Row::int($row, 'created_at', 0, 0), Row::int($row, 'last_success', 0, 0), $members, $readings);
	}
}
