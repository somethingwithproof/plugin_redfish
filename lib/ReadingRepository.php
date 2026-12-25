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
 * The reading cache. One BMC's results are written in one transaction, so
 * an interrupted run leaves either the previous cache or the new one, never
 * a mix (REQ-COLL-005). The transaction locks the BMC's lease row first and
 * writes nothing unless this worker still holds it.
 */
final class ReadingRepository {
	/**
	 * Initialize a new ReadingRepository instance.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * @param ?DiscoveryPlan $plan        a plan discovered in this run, to store
	 * @param ?Observation   $observation what this run read
	 * @param bool           $complete    every target was read: members not seen are gone
	 * @param bool           $markStale   rediscover on the next run
	 */
	public function commit(int $bmcId, string $holder, int $now, BmcHealth $health, ?DiscoveryPlan $plan, ?Observation $observation, bool $complete, bool $markStale): bool {
		if (!TransactionStateRepository::begin($this->connection)) {
			return false;
		}

		$held = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_redfish_lease WHERE bmc_id = ? AND holder = ? AND expires_at >= ? FOR UPDATE', [$bmcId, $holder, $now], '', false, $this->connection) === 1;
		$ok   = $held && $this->writeResults($bmcId, $now, $health, $plan, $observation, $complete, $markStale);

		if (!$ok || !TransactionStateRepository::commit($this->connection)) {
			TransactionStateRepository::rollback($this->connection);

			return false;
		}

		return true;
	}

	/**
	 * Mirror one remotely collected BMC's readings, members, discovery, and health
	 * to the main Cacti database so multi-poller rack power summaries and main
	 * health views see remotely polled members. Verifies the BMC is owned by the
	 * reporting remote poller before writing.
	 *
	 * @param int            $bmcId       BMC identifier
	 * @param int            $pollerId    reporting remote poller identifier (> MAIN_POLLER)
	 * @param int            $now         observation timestamp
	 * @param BmcHealth      $health      updated health snapshot
	 * @param ?DiscoveryPlan $plan        newly discovered plan, if any
	 * @param ?Observation   $observation collected readings and members
	 * @param bool           $complete    every target was read
	 * @param bool           $markStale   mark discovery stale
	 * @return bool
	 */
	public function mirrorFromRemote(int $bmcId, int $pollerId, int $now, BmcHealth $health, ?DiscoveryPlan $plan, ?Observation $observation, bool $complete, bool $markStale): bool {
		if ($bmcId <= 0 || $pollerId <= Bmc::MAIN_POLLER) {
			return false;
		}

		if (!TransactionStateRepository::begin($this->connection)) {
			return false;
		}

		$owned = (int) db_fetch_cell_prepared(
			'SELECT COUNT(*) FROM plugin_redfish_bmc WHERE id = ? AND poller_id = ?',
			[$bmcId, $pollerId],
			'',
			true,
			$this->connection
		) === 1;

		$ok = $owned && $this->writeResults($bmcId, $now, $health, $plan, $observation, $complete, $markStale);

		if (!$ok || !TransactionStateRepository::commit($this->connection)) {
			TransactionStateRepository::rollback($this->connection);

			return false;
		}

		return true;
	}

	/**
	 * Write discovery, members, readings, and health inside an open transaction.
	 *
	 * @param int            $bmcId
	 * @param int            $now
	 * @param BmcHealth      $health
	 * @param ?DiscoveryPlan $plan
	 * @param ?Observation   $observation
	 * @param bool           $complete
	 * @param bool           $markStale
	 * @return bool
	 */
	private function writeResults(int $bmcId, int $now, BmcHealth $health, ?DiscoveryPlan $plan, ?Observation $observation, bool $complete, bool $markStale): bool {
		$ok = true;

		if ($plan !== null) {
			$ok = TransactionStateRepository::write('REPLACE INTO plugin_redfish_discovery (bmc_id, fingerprint, redfish_version, vendor, product, family, features, sessions_path, generation, chassis, targets, plan, status, stale, discovered_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
				$bmcId, $plan->fingerprint, $plan->redfishVersion, $plan->vendor, $plan->product, $plan->family, implode(',', $plan->features), $plan->sessionsPath,
				$plan->generation(), count($plan->chassis), count($plan->targets), $plan->planJson(), 'ok', '', $now,
			], $this->connection);
		}

		if ($ok && $markStale) {
			$ok = TransactionStateRepository::write("UPDATE plugin_redfish_discovery SET stale = 'on' WHERE bmc_id = ?", [$bmcId], $this->connection);
		}

		foreach ($ok && $observation !== null ? $observation->members : [] as $member) {
			// A member seen present stays expected until it is accepted again.
			$ok = $ok && TransactionStateRepository::write("INSERT INTO plugin_redfish_member (bmc_id, member_key, kind, chassis_id, name, source, presence, expected, first_seen, last_seen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE kind = VALUES(kind), chassis_id = VALUES(chassis_id), name = VALUES(name), source = VALUES(source), presence = VALUES(presence), expected = IF(VALUES(presence) = 'present', 'on', expected), last_seen = VALUES(last_seen)", [
				$bmcId, $member->key, $member->kind, substr($member->chassis, 0, 64), $member->name, $member->source, $member->absent ? 'absent' : 'present', $member->absent ? '' : 'on', $now, $now,
			], $this->connection);
		}

		foreach ($ok && $observation !== null ? $observation->readings : [] as $reading) {
			$ok = $ok && TransactionStateRepository::write('REPLACE INTO plugin_redfish_reading (bmc_id, member_key, metric, value, unit, source, rule, state, observed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
				$bmcId, $reading->member, $reading->metric, $reading->value, $reading->unit, $reading->source, substr($reading->rule, 0, 32), substr($reading->state, 0, 32), $now,
			], $this->connection);
		}

		if ($ok && $complete) {
			$ok = TransactionStateRepository::write("UPDATE plugin_redfish_member SET presence = 'gone' WHERE bmc_id = ? AND last_seen < ?", [$bmcId, $now], $this->connection);
		}

		if ($ok) {
			$row     = $health->toRow();
			$columns = array_keys($row);
			$update  = implode(', ', array_map(static fn (string $c): string => "$c = VALUES($c)", array_slice($columns, 1)));
			$ok      = TransactionStateRepository::write('INSERT INTO plugin_redfish_health (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ") ON DUPLICATE KEY UPDATE $update", array_values($row), $this->connection);
		}

		return $ok;
	}

	/**
	 * Cached readings of one BMC, for the health page.
	 *
	 * @return list<array{member: string, metric: string, value: ?float, unit: string, rule: string, observed_at: int}>
	 */
	public function forBmc(int $bmcId): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared('SELECT member_key, metric, value, unit, rule, observed_at FROM plugin_redfish_reading WHERE bmc_id = ? ORDER BY member_key, metric', [$bmcId], true, $this->connection)) as $row) {
			$out[] = [
				'member'      => Row::string($row, 'member_key'),
				'metric'      => Row::string($row, 'metric'),
				'value'       => Row::float($row, 'value'),
				'unit'        => Row::string($row, 'unit'),
				'rule'        => Row::string($row, 'rule'),
				'observed_at' => Row::int($row, 'observed_at', 0, 0),
			];
		}

		return $out;
	}

	/**
	 * The last stored node health, however old, or null when it is unknown.
	 */
	public function nodeHealth(int $bmcId): ?float {
		$rows = Row::rows(db_fetch_assoc_prepared("SELECT value FROM plugin_redfish_reading WHERE bmc_id = ? AND member_key = ? AND metric = 'health_code'", [$bmcId, Member::NODE], true, $this->connection));

		return $rows === [] ? null : Row::float($rows[0], 'value');
	}

	/**
	 * Kinds of the members IPMI has reported and not dropped since.
	 *
	 * @return list<string>
	 */
	public function ipmiKinds(int $bmcId): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared("SELECT DISTINCT kind FROM plugin_redfish_member WHERE bmc_id = ? AND chassis_id = ? AND presence <> 'gone'", [$bmcId, IpmiNormalizer::CHASSIS_ID], true, $this->connection)) as $row) {
			$out[] = Row::string($row, 'kind');
		}

		return $out;
	}

	/**
	 * Member counts by kind and presence.
	 *
	 * @return array<string, int> "kind presence" => count
	 */
	public function memberCounts(int $bmcId): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared('SELECT kind, presence, COUNT(*) AS n FROM plugin_redfish_member WHERE bmc_id = ? GROUP BY kind, presence ORDER BY kind, presence', [$bmcId], true, $this->connection)) as $row) {
			$out[Row::string($row, 'kind') . ' ' . Row::string($row, 'presence')] = Row::int($row, 'n', 0, 0);
		}

		return $out;
	}
}
