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
 * Read-only IPMI over LAN (lanplus) fallback collector (REQ-IPMI-001 to
 * REQ-IPMI-013).
 *
 * Executes ipmitool via array-form proc_open() so no shell is ever invoked.
 * Credentials are delivered via IPMITOOL_PASSWORD in the child process
 * environment (-E) or via a mode-0600 temporary file (-f) removed in finally,
 * never on CLI argv. Output size and wall-clock execution time are bounded.
 */
final class IpmiClient {
	/**
	 * Max output bytes constant.
	 */
	public const MAX_OUTPUT_BYTES = 262144;
	/**
	 * Default binary constant.
	 */
	public const DEFAULT_BINARY   = 'ipmitool';

	/**
	 * @param ?\Closure(list<string>, array<string, string>, int): array{exit: int, stdout: string, stderr: string} $runner
	 */
	public function __construct(
		private readonly string $binary = self::DEFAULT_BINARY,
		private readonly int $timeoutSeconds = 10,
		private readonly string $authMode = IpmiCommand::AUTH_ENV,
		private readonly ?\Closure $runner = null,
	) {
	}

	/**
	 * Collect all read-only IPMI datasets for one BMC and normalize them into
	 * the standard Observation model. Node values are left to the caller.
	 *
	 * @param ?list<string>    $failed set to the member kinds whose query failed
	 * @param-out list<string> $failed
	 * @throws ClientError
	 */
	public function collect(Bmc $bmc, string $username, Secret $password, Redactor $redactor, ?array &$failed = null): Observation {
		$redactor->add($password);

		// Run the mandatory temperature query first so unreachable hosts or
		// rejected credentials fail immediately without extra round-trips.
		$temp = $this->runOperation($bmc, $username, $password, IpmiCommand::OP_SDR_TEMPERATURE, $redactor, false);
		$dcmi = $this->runOperation($bmc, $username, $password, IpmiCommand::OP_DCMI_POWER, $redactor, true);
		$fan  = $this->runOperation($bmc, $username, $password, IpmiCommand::OP_SDR_FAN, $redactor, true, $fanOk);
		$psu  = $this->runOperation($bmc, $username, $password, IpmiCommand::OP_SDR_PSU, $redactor, true, $psuOk);
		$chas = $this->runOperation($bmc, $username, $password, IpmiCommand::OP_CHASSIS_STATUS, $redactor, true);

		$failed = array_keys(array_filter(['fan' => !$fanOk, 'psu' => !$psuOk]));

		return IpmiNormalizer::normalizeAll($dcmi, $temp, $fan, $psu, $chas);
	}

	/**
	 * Execute a single allowlisted read-only IPMI operation.
	 *
	 * @param ?bool    $answered set to whether the command succeeded
	 * @param-out bool $answered
	 * @throws ClientError
	 */
	public function runOperation(Bmc $bmc, string $username, Secret $password, string $operation, Redactor $redactor, bool $optional = false, ?bool &$answered = null): string {
		$result   = $this->invoke($bmc, $username, $password, $operation, false);
		$answered = $result['exit'] === 0;

		if ($result['exit'] !== 0) {
			$err = strtolower($redactor->clean($result['stderr']));

			if (self::isAuthFailure($err)) {
				throw new ClientError(FailureClass::AuthRejected, 0, true);
			}

			// ipmitool 1.8.19 hides RAKP authentication diagnostics behind -v
			// verbosity and prints only "Unable to establish IPMI v2 / RMCP+ session"
			// at default verbosity. Probe once with -v to separate auth failures
			// from genuine connection errors without changing SDR stdout format.
			if (str_contains($err, 'unable to establish')) {
				$probe = $this->invoke($bmc, $username, $password, IpmiCommand::OP_CHASSIS_STATUS, true);

				if ($probe['exit'] !== 0) {
					$probeErr = strtolower($redactor->clean($probe['stderr']));

					if (self::isAuthFailure($probeErr)) {
						throw new ClientError(FailureClass::AuthRejected, 0, true);
					}

					if (!$optional && (str_contains($probeErr, 'timed out') || str_contains($probeErr, 'timeout'))) {
						throw new ClientError(FailureClass::Timeout, 0, true);
					}
				}
			}

			if ($optional) {
				return '';
			}

			if (str_contains($err, 'timed out') || str_contains($err, 'timeout')) {
				throw new ClientError(FailureClass::Timeout, 0, true);
			}

			if (str_contains($err, 'unable to establish') || str_contains($err, 'could not open')) {
				throw new ClientError(FailureClass::ConnectRefused, 0, true);
			}

			throw new ClientError(FailureClass::ServiceUnavailable, 0, true);
		}

		return $result['stdout'];
	}

	/**
	 * Invoke one ipmitool command with credential delivery and cleanup.
	 *
	 * @return array{exit: int, stdout: string, stderr: string}
	 * @throws ClientError
	 */
	private function invoke(Bmc $bmc, string $username, Secret $password, string $operation, bool $verbose): array {
		$passwordFile = '';
		$env          = [];

		if ($this->authMode === IpmiCommand::AUTH_FILE) {
			$passwordFile = self::writePasswordFile($password);
		} else {
			$env['IPMITOOL_PASSWORD'] = $password->reveal();
		}

		try {
			$argv = IpmiCommand::argv($this->binary, $bmc->address, $username, $operation, $this->authMode, $passwordFile, $this->timeoutSeconds, $verbose);

			return $this->runner !== null
				? ($this->runner)($argv, $env, $this->timeoutSeconds)
				: self::executeProcess($argv, $env, $this->timeoutSeconds);
		} finally {
			if ($passwordFile !== '' && is_file($passwordFile)) {
				@unlink($passwordFile);
			}
		}
	}

	/**
	 * Whether redacted ipmitool stderr indicates an authentication or privilege rejection.
	 *
	 * @param string $lowerStderr lowercased redacted stderr
	 * @return bool
	 */
	private static function isAuthFailure(string $lowerStderr): bool {
		foreach ([
			'unauthorized',
			'authentication',
			'invalid user',
			'password',
			'rakp 2 hmac is invalid',
			'rakp 4 integrity',
			'invalid integrity check',
			'insufficient privilege',
			'invalid role',
		] as $needle) {
			if (str_contains($lowerStderr, $needle)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Create a mode-0600 temporary password file in a verified private directory.
	 *
	 * @param Secret      $password BMC password
	 * @param string|null $baseDir  parent temp directory (defaults to sys_get_temp_dir())
	 * @return string path to the newly created mode-0600 password file
	 * @throws ClientError
	 */
	public static function writePasswordFile(Secret $password, ?string $baseDir = null): string {
		if (!function_exists('posix_geteuid')) {
			throw new ClientError(FailureClass::CredentialUnavailable);
		}

		$euid     = posix_geteuid();
		$base     = rtrim($baseDir ?? sys_get_temp_dir(), '/');
		$dir      = $base . '/redfish-ipmi-' . $euid;
		$oldUmask = umask(0077);

		try {
			clearstatcache(true, $dir);
			$stat = is_link($dir) || file_exists($dir) ? lstat($dir) : false;

			if ($stat === false) {
				if (!@mkdir($dir, 0700)) {
					throw new ClientError(FailureClass::CredentialUnavailable);
				}

				clearstatcache(true, $dir);
				$stat = is_link($dir) || file_exists($dir) ? lstat($dir) : false;
			}

			// Reject symlinks, non-directories, foreign owners, or permissive modes.
			if (
				$stat === false
				|| ($stat['mode'] & 0170000) !== 0040000
				|| $stat['uid'] !== $euid
				|| ($stat['mode'] & 0777) !== 0700
			) {
				throw new ClientError(FailureClass::CredentialUnavailable);
			}

			$path = $dir . '/pw-' . bin2hex(random_bytes(16));
			$fh   = @fopen($path, 'xb');

			if ($fh === false) {
				throw new ClientError(FailureClass::CredentialUnavailable);
			}

			try {
				$fstat = fstat($fh);

				if (
					$fstat === false
					|| ($fstat['mode'] & 0170000) !== 0100000
					|| $fstat['uid'] !== $euid
					|| ($fstat['mode'] & 0777) !== 0600
				) {
					throw new ClientError(FailureClass::CredentialUnavailable);
				}

				$raw = $password->reveal();
				$n   = fwrite($fh, $raw);

				if ($n === false || $n !== strlen($raw)) {
					throw new ClientError(FailureClass::CredentialUnavailable);
				}
			} catch (\Throwable $e) {
				fclose($fh);
				@unlink($path);

				throw $e;
			}

			fclose($fh);

			return $path;
		} finally {
			umask($oldUmask);
		}
	}

	/**
	 * Run an argv array via proc_open() without a shell, enforcing output size
	 * and wall-clock time bounds.
	 *
	 * @param list<string>          $argv
	 * @param array<string, string> $env
	 * @return array{exit: int, stdout: string, stderr: string}
	 * @throws ClientError
	 */
	public static function executeProcess(array $argv, array $env, int $timeoutSeconds): array {
		$descriptors = [
			0 => ['file', '/dev/null', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		];

		$baseEnv = [
			'PATH'   => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
			'LC_ALL' => 'C',
		];

		$pipes   = [];
		$process = @proc_open($argv, $descriptors, $pipes, null, $baseEnv + $env);

		if (!is_resource($process) || !isset($pipes[1], $pipes[2]) || !is_resource($pipes[1]) || !is_resource($pipes[2])) {
			foreach ($pipes as $pipe) {
				if (is_resource($pipe)) {
					fclose($pipe);
				}
			}

			if (is_resource($process)) {
				proc_close($process);
			}

			throw new ClientError(FailureClass::ServiceUnavailable);
		}

		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		$stdout   = '';
		$stderr   = '';
		$deadline = microtime(true) + max(1, $timeoutSeconds);
		$timedOut = false;
		$exitCode = null;

		try {
			while (true) {
				$status = proc_get_status($process);

				if (!$status['running'] && $exitCode === null && $status['exitcode'] !== -1) {
					$exitCode = $status['exitcode'];
				}

				$read = [];

				if (!feof($pipes[1])) {
					$read[] = $pipes[1];
				}

				if (!feof($pipes[2])) {
					$read[] = $pipes[2];
				}

				if ($read === [] && !$status['running']) {
					break;
				}

				$remaining = $deadline - microtime(true);

				if ($remaining <= 0.0) {
					$timedOut = true;
					proc_terminate($process);

					break;
				}

				if ($read !== []) {
					$write  = null;
					$except = null;
					$sec    = (int) floor($remaining);
					$usec   = (int) (($remaining - $sec) * 1_000_000);
					@stream_select($read, $write, $except, $sec, $usec);

					foreach ($read as $stream) {
						$chunk = fread($stream, 8192);

						if (!is_string($chunk) || $chunk === '') {
							continue;
						}

						if ($stream === $pipes[1]) {
							if (strlen($stdout) + strlen($chunk) > self::MAX_OUTPUT_BYTES) {
								proc_terminate($process);

								throw new ClientError(FailureClass::TooLarge, 0, true);
							}

							$stdout .= $chunk;
						} else {
							$stderr .= substr($chunk, 0, max(0, 16384 - strlen($stderr)));
						}
					}
				} elseif ($status['running']) {
					usleep(10000);
				}
			}
		} finally {
			fclose($pipes[1]);
			fclose($pipes[2]);

			$closedExit = proc_close($process);
		}

		if ($timedOut) {
			throw new ClientError(FailureClass::Timeout, 0, true);
		}

		// On PHP 8.2, proc_close() returns -1 once proc_get_status() has reaped
		// the child; fall back to the first terminal exit code observed above.
		$exit = $closedExit === -1 && $exitCode !== null ? $exitCode : $closedExit;

		return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
	}
}
