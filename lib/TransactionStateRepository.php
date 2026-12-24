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
 * Ends a transaction whatever state a failure left it in.
 */
final class TransactionStateRepository {
	/**
	 * End whatever transaction is open. Sent even when none seems to be:
	 * after a deadlock MariaDB 10.6 reports none, yet holds the next writes
	 * in one and drops them when the connection closes. It does nothing when
	 * none is open, where PDO's own rollback would throw.
	 *
	 * @param \PDO|false $connection false for Cacti's default connection
	 *
	 * @return bool
	 */
	public static function rollback(\PDO|false $connection): bool {
		return db_execute_prepared('ROLLBACK', [], false, $connection) !== false;
	}
}
