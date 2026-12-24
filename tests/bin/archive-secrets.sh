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

# Scan the release archive for secrets with gitleaks (REQ-QUAL-004). Run from
# any directory, with gitleaks on the PATH:
#
#   sh tests/bin/archive-secrets.sh
#
# The archive is what a release ships: git archive of HEAD with the
# export-ignore rules. A private key made for this run is then added to the
# unpacked copy and must be found, so a scan that detects nothing fails.
set -eu

repo=$(cd "$(dirname "$0")/../.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

mkdir "$work/release"
git -C "$repo" archive --format=tar --output="$work/release.tar" HEAD
tar -xf "$work/release.tar" -C "$work/release"
[ -f "$work/release/setup.php" ] || { echo "FAIL the archive has no setup.php" >&2; exit 1; }

# Nothing may excuse a finding: no allow comment, ignore file, or other
# configuration. gitleaks itself skips some types, such as images and lock
# files, so a key in one of those is not found.
unset GITLEAKS_CONFIG GITLEAKS_CONFIG_TOML
excuses=$(find "$work/release" -name '.gitleaks*')
[ -z "$excuses" ] || { echo "FAIL the archive holds a gitleaks configuration: $excuses" >&2; exit 1; }

scan() {
	(cd "$work" && gitleaks dir "$1" --redact --no-banner --verbose --ignore-gitleaks-allow --exit-code 9)
}

rc=0
scan release || rc=$?
[ "$rc" -eq 0 ] || { echo "FAIL the scan of the release archive ended with $rc" >&2; exit 1; }
echo "PASS no secret in the release archive ($(find "$work/release" -type f | wc -l | tr -d ' ') files)"

openssl genrsa -out "$work/release/lib/planted.php" 2048 2> /dev/null
rc=0
scan release > /dev/null 2>&1 || rc=$?
[ "$rc" -eq 9 ] || { echo "FAIL a planted private key was not found (exit $rc)" >&2; exit 1; }
echo "PASS a private key planted in the archive is found"
