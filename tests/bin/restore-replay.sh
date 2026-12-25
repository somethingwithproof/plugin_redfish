#!/bin/sh
# SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
# SPDX-License-Identifier: GPL-2.0-or-later
#
# This file is part of plugin_redfish, a plugin for Cacti.
# https://github.com/somethingwithproof/plugin_redfish
#
# This program is free software; you can redistribute it and/or modify it
# under the terms of the GNU General Public License as published by the Free
# Software Foundation; either version 2 of the License, or (at your option)
# any later version.
#
# This program is distributed in the hope that it will be useful, but WITHOUT
# ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
# FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
# more details.

# Backup, restore, the vault key, and a full table (tests/bin/restore-flow.php). Run from the
# root of a disposable Cacti install with the plugin enabled:
#
#   REDFISH_TEST_DATABASE=disposable REDFISH_TEST_MYSQL_DEFAULTS=<client defaults file> \
#     sh plugins/redfish/tests/bin/restore-replay.sh
#
# Drops and restores the Cacti database and empties rra/. The defaults file
# needs an account that may do that. Exits non-zero on a failure.
set -u

[ "${REDFISH_TEST_DATABASE:-}" = disposable ] || { echo "Set REDFISH_TEST_DATABASE=disposable" >&2; exit 2; }
[ -r "${REDFISH_TEST_MYSQL_DEFAULTS:-}" ] || { echo "Set REDFISH_TEST_MYSQL_DEFAULTS to a readable client defaults file" >&2; exit 2; }
[ -f poller.php ] && [ -d rra ] || { echo "Run from the Cacti root" >&2; exit 2; }

DB=$(php -r 'chdir("."); include("./include/cli_check.php"); print $database_default;')
case "$DB" in
	'' | *[!A-Za-z0-9_]*) echo "Cannot read a plain database name from include/config.php" >&2; exit 2 ;;
esac
DUMP=$(command -v mariadb-dump || command -v mysqldump) || exit 2
CLIENT=$(command -v mariadb || command -v mysql) || exit 2
REDFISH_RESTORE_DIR=$(mktemp -d) || exit 2
export REDFISH_RESTORE_DIR
trap 'find "$REDFISH_RESTORE_DIR" -delete' EXIT
trap 'exit 1' HUP INT TERM
# The fake BMC keeps its certificates in the temporary directory.
export TMPDIR="$REDFISH_RESTORE_DIR"
ROOT=$(pwd -P)
fail=0

flow() {
	php plugins/redfish/tests/bin/restore-flow.php "$1" || fail=1
}

sql() {
	"$CLIENT" --defaults-file="$REDFISH_TEST_MYSQL_DEFAULTS" "$@" || fail=1
}

# The poller starts jobs in the background; they must not write during the
# backup or after the restore. Another Cacti on the host is left out of it.
poll() {
	# RRDtool refuses a second update in the same second.
	sleep 1
	php poller.php --poller=1 --force > "$REDFISH_RESTORE_DIR/poll.txt" 2>&1 || { fail=1; tail -5 "$REDFISH_RESTORE_DIR/poll.txt"; }
	for _ in $(seq 1 120); do
		busy=0
		for f in /proc/[0-9]*/cmdline; do
			case $(tr '\0' ' ' 2> /dev/null < "$f") in
				*" $ROOT"/*poller_*.php* | *" $ROOT"/cmd.php* | *" $ROOT"/script_server.php*) busy=1 ;;
			esac
		done
		[ "$busy" -eq 0 ] && return 0
		sleep 1
	done
	echo "FAIL background poller jobs did not finish"
	fail=1
}

flow setup
poll
flow snapshot
[ "$fail" -eq 0 ] || { echo "restore replay stopped before the backup"; exit 1; }

echo "== backup"
"$DUMP" --defaults-file="$REDFISH_TEST_MYSQL_DEFAULTS" --single-transaction --routines "$DB" > "$REDFISH_RESTORE_DIR/cacti.sql" \
	|| { echo "FAIL the database backup failed"; exit 1; }
tar -C rra -cf "$REDFISH_RESTORE_DIR/rra.tar" . || { echo "FAIL the RRD backup failed"; exit 1; }

flow drift

echo "== restore"
sql -e "DROP DATABASE \`$DB\`; CREATE DATABASE \`$DB\`"
sql "$DB" < "$REDFISH_RESTORE_DIR/cacti.sql"
find rra -mindepth 1 -delete
tar -C rra -xf "$REDFISH_RESTORE_DIR/rra.tar" || fail=1

flow verify
poll
flow resumed

echo "== full table"
sql "$DB" -e "CREATE TRIGGER redfish_fixture_full BEFORE INSERT ON plugin_redfish_reading FOR EACH ROW SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1114, MESSAGE_TEXT = 'fixture table full'"
flow full
sql "$DB" -e "DROP TRIGGER redfish_fixture_full"
flow recovered

echo "restore replay fail=$fail"
exit "$fail"
