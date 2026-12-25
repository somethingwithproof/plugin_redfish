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
 * One collector worker on one poller (REQ-COLL-001 to REQ-COLL-007).
 *
 * It reads only enabled BMCs of its poller, least recently attempted first,
 * stops starting BMCs when its time budget is spent, and holds a lease for
 * each BMC it reads, so workers never share a BMC. Every BMC's results are
 * committed in one transaction. A failing BMC backs off exponentially from
 * its interval to BACKOFF_CAP and is reset by a success.
 *
 * Sessions follow docs/research/sessions.md: one per run, deleted in a
 * finally path; a session POST that lost its response leaves a pending
 * marker, and the next run deletes the user's stale sessions after login;
 * three lost responses in a row stop logins until an administrator acts.
 * Basic is used only when the BMC allows it and sessions are unavailable.
 */
final class Collector {
	/**
	 * Due slack constant.
	 */
	public const DUE_SLACK      = 30;
	/**
	 * Backoff cap constant.
	 */
	public const BACKOFF_CAP    = 3600;
	/**
	 * Session budget constant.
	 */
	public const SESSION_BUDGET = 3;
	/**
	 * Rediscover after failures constant.
	 */
	public const REDISCOVER_AFTER_FAILURES = 3;

	/** Failure classes that end the reading of targets for this run. */
	private const STOP = [
		FailureClass::Timeout, FailureClass::Throttled, FailureClass::ServiceUnavailable, FailureClass::ServerError,
		FailureClass::AuthRejected, FailureClass::RequestBudget, FailureClass::ConnectRefused, FailureClass::DnsFailed,
		FailureClass::AddressRefused, FailureClass::OperationRefused, FailureClass::Deadline,
	];

	/** When the lease on the BMC being collected expires. */
	private int $leaseExpires = 0;

	/**
	 * Initialize a new Collector instance.
	 *
	 * @param BmcRepository $bmcs
	 * @param CredentialStore $credentials
	 * @param LeaseRepository $leases
	 * @param HealthRepository $health
	 * @param DiscoveryRepository $discovery
	 * @param ReadingRepository $readings
	 * @param ClientFactory $clients
	 * @param Settings $settings
	 * @param Clock $clock
	 * @param string $holder
	 * @param IpmiClient|null $ipmi
	 * @param ReadingRepository|null $mainReadings main Cacti DB reading repository for remote poller mirroring
	 */
	public function __construct(
		private readonly BmcRepository $bmcs,
		private readonly CredentialStore $credentials,
		private readonly LeaseRepository $leases,
		private readonly HealthRepository $health,
		private readonly DiscoveryRepository $discovery,
		private readonly ReadingRepository $readings,
		private readonly ClientFactory $clients,
		private readonly Settings $settings,
		private readonly Clock $clock,
		private readonly string $holder,
		private readonly ?IpmiClient $ipmi = null,
		private readonly ?ReadingRepository $mainReadings = null,
	) {
	}

	/**
	 * Seconds after a run's start when the BMC is due again: its interval
	 * less a slack of a tenth of it, at most DUE_SLACK, because each run
	 * starts a few seconds after its poller cycle.
	 */
	public static function dueAfter(int $interval): int {
		return $interval - min(self::DUE_SLACK, intdiv($interval, 10));
	}

	/**
	 * Seconds to wait after the $failures-th failure in a row: the interval
	 * doubled per failure, at least Retry-After, at most BACKOFF_CAP.
	 */
	public static function backoff(int $interval, int $failures, int $retryAfter): int {
		$wait = $interval * (2 ** min(20, max(0, $failures - 1)));

		return min(self::BACKOFF_CAP, max($wait, $retryAfter));
	}

	/**
	 * @return array{bmcs: int, collected: int, skipped: int, requests: int, stopped_early: bool}
	 */
	public function run(int $pollerId, int $budgetSeconds, bool $force = false): array {
		$started   = $this->clock->now();
		$collected = 0;
		$skipped   = 0;
		$requests  = 0;
		$bmcs      = $this->bmcs->enabledForPoller($pollerId);
		$lastRun   = [];

		// An attempt is recorded by the lease, which a run that overran its
		// budget may still have taken even if its results were never written.
		foreach ($bmcs as $bmc) {
			$lastRun[$bmc->id] = $this->leases->lastAcquired($bmc->id);
		}

		usort($bmcs, static fn (Bmc $a, Bmc $b): int => [$lastRun[$a->id], $a->id] <=> [$lastRun[$b->id], $b->id]);

		foreach ($bmcs as $bmc) {
			$now = $this->clock->now();

			if ($now - $started >= $budgetSeconds) {
				Log::info(sprintf('Collector budget of %d seconds spent; remaining BMCs resume next run', $budgetSeconds));

				return ['bmcs' => count($bmcs), 'collected' => $collected, 'skipped' => $skipped, 'requests' => $requests, 'stopped_early' => true];
			}

			$previous = $this->health->find($bmc->id);

			if ($previous === null || (!$force && $previous->backoffUntil > $now)) {
				$skipped++;

				continue;
			}

			$notSince = $force ? $now : $now - self::dueAfter($this->settings->collectInterval);

			// The lease covers the budget plus room for the last read and
			// the logout to finish (see collect()).
			$leaseSeconds = $budgetSeconds + 2 * $this->requestReserve() + 10;

			if (!$this->leases->acquire($bmc->id, $this->holder, $leaseSeconds, $notSince)) {
				$skipped++;

				continue;
			}

			$this->leaseExpires = $now + $leaseSeconds;

			try {
				$used = $this->collect($bmc, $previous);

				if ($used === null) {
					$skipped++;
				} else {
					$collected++;
					$requests += $used;
				}
			} finally {
				$this->leases->release($bmc->id, $this->holder);
			}
		}

		return ['bmcs' => count($bmcs), 'collected' => $collected, 'skipped' => $skipped, 'requests' => $requests, 'stopped_early' => false];
	}

	/**
	 * Read one BMC under a lease this worker holds. Returns the requests
	 * sent, or null when the BMC was not attempted.
	 */
	public function collect(Bmc $bmc, BmcHealth $previous): ?int {
		$started  = $this->clock->now();
		$expires  = $this->leaseExpires > 0 ? $this->leaseExpires : $started + $this->settings->collectorBudget + 2 * $this->requestReserve() + 10;
		$t0       = microtime(true);
		$redactor = new Redactor();

		try {
			$resolved = $this->credentials->resolve($bmc->credentialId);
		} catch (CredentialError $e) {
			// No fallback to another credential or a default (REQ-CRED-005).
			Log::warning(sprintf('BMC %d: credential unavailable: %s', $bmc->id, $e->getMessage()));
			$this->finish($bmc, $previous, $started, $t0, FailureClass::CredentialUnavailable, 0, null, null, false, false, null, []);

			return 0;
		}

		$credential = $resolved['credential'];
		$password   = $resolved['password'];
		$redactor->add($password);

		// A rejected credential is not tried again until it changes, so a
		// shared BMC account is not locked out by retries.
		if ($previous->reachability === Reachability::AuthFailed && $previous->authCredentialId === $bmc->credentialId && $previous->authRevision === $credential->revision) {
			return null;
		}

		if ($previous->sessionsLost >= self::SESSION_BUDGET) {
			$this->finish($bmc, $previous, $started, $t0, FailureClass::SessionBudget, 0, null, null, false, false, null, ['sessions_lost' => $previous->sessionsLost]);

			return 0;
		}

		$endpoint   = Endpoint::forBmc($bmc);
		// One full request fits between each deadline and the next: reads
		// stop first, then the session DELETE, then the lease expires, so no
		// request outlives the lease (GuardedTransport).
		$reserve    = $this->requestReserve();
		$client     = $this->clients->client($bmc, $redactor, $this->clock, $expires - 2 * $reserve, $expires - $reserve);
		$discoverer = new Discoverer($client, $endpoint);
		$stored     = $this->discovery->find($bmc->id);
		$failure    = null;
		$retryAfter = 0;
		$newPlan    = null;
		$plan       = null;
		$obs        = null;
		$complete   = false;
		$markStale  = false;
		$rejected   = false;
		$oldPending = $previous->sessionPending;
		$staleUri   = $previous->sessionUri;
		$ownPending = false;
		$lost       = $previous->sessionsLost;
		$authMode   = '';
		$generation = '';

		try {
			$root     = $client->serviceRoot();
			$sessions = $discoverer->sessionsPath($root);

			if ($sessions !== '') {
				$client->guard()->allowSessions($sessions);

				if (!$this->health->markSessionPending($bmc->id, $this->holder, $this->clock->now())) {
					// The lease is gone; another worker owns the BMC now.
					return null;
				}

				$ownPending = true;

				try {
					$session = $client->login($credential->username, $password);
					$lost    = 0;
				} catch (ClientError $e) {
					$ownPending = !self::definitive($e);

					if ($ownPending) {
						$lost++;

						throw new ClientError(FailureClass::SessionLost);
					}

					if ($e->class !== FailureClass::SessionsUnavailable || !$bmc->basicFallback) {
						$rejected = $e->class === FailureClass::AuthRejected;

						throw $e;
					}

					$client->useBasic($credential->username, $password);
				}

				$ownPending = false;

				if (isset($session) && !$this->health->recordSession($bmc->id, $this->holder, $session->path, $this->clock->now())) {
					// The lease is gone; leave the BMC to its new holder.
					$client->logout();

					return null;
				}
			} elseif ($bmc->basicFallback) {
				$client->useBasic($credential->username, $password);
			} else {
				throw new ClientError(FailureClass::SessionsUnavailable);
			}

			$authMode = $client->authMode();

			// A previous run that crashed or failed to log out left its
			// session path; delete that session, and only that one. A login
			// whose response was lost left no path, so its session cannot
			// be told apart from others and is left to the BMC's timeout.
			// A BMC that reuses session ids can give this run's login the path
			// of the old one, which then no longer exists.
			if ($staleUri !== '' && $staleUri === $client->session()?->path) {
				$staleUri = '';
			}

			if ($staleUri !== '') {
				if ($client->guard()->isSessionMember($staleUri)) {
					$client->guard()->grantDelete($staleUri);
					$staleUri = $client->deleteSession($staleUri) ? '' : $staleUri;
				} else {
					$staleUri = '';
				}
			}

			if ($oldPending) {
				Log::info(sprintf('BMC %d (%s): an earlier login response was lost; its session, if any, closes on the BMC session timeout', $bmc->id, $bmc->name));
				$oldPending = false;
			}

			$plan = $stored['plan'];

			if ($plan === null || $stored['stale'] || $plan->fingerprint !== ServiceRoot::fingerprint($root)
				|| $started - $stored['discovered_at'] >= $this->settings->discoverInterval || $previous->failures >= self::REDISCOVER_AFTER_FAILURES) {
				$plan = $newPlan = $discoverer->discover($root, $plan);
			}

			[$obs, $rediscover, $complete, $stop, $unread] = $this->readTargets($client, $plan, $endpoint, $stored['plan']);

			// A target that vanished or changed type: rediscover at once,
			// once per run, and read again.
			if ($rediscover && $newPlan === null && $stop === null) {
				// Discovery can time out on a replacement's Metrics link.
				// Save the independent node readings before probing it.
				$obs->merge(Normalizer::node($obs, $plan->primaryChassis, $unread, $unread ? $this->readings->nodeHealth($bmc->id) : null));
				$plan = $newPlan = $discoverer->discover($root, $plan);
				[$retry, $rediscover, $complete, $stop, $unread] = $this->readTargets($client, $plan, $endpoint, $stored['plan']);
				$retry->retainPsuInvalidations($obs, $complete);
				$obs = $retry;
			}

			$markStale = $rediscover;
			$obs->merge(Normalizer::node($obs, $plan->primaryChassis, $unread, $unread ? $this->readings->nodeHealth($bmc->id) : null));

			if ($stop !== null) {
				throw $stop;
			}
		} catch (ClientError $e) {
			$failure    = $e->class;
			$retryAfter = $e->retryAfter;
			$rejected   = $rejected || ($e->class === FailureClass::AuthRejected && $client->authMode() === 'basic');
		} catch (TransportError $e) {
			$failure = $e->class;
		} catch (\Throwable $e) {
			// Never end the run here: the session must still be deleted and
			// the lease released. The message may quote the BMC, so only the
			// class is logged.
			$failure = FailureClass::Malformed;
			Log::error(sprintf('BMC %d (%s): unexpected %s while collecting', $bmc->id, $bmc->name, $e::class));
		} finally {
			// Every session is deleted, on error paths too (REQ-RF-004).
			$own = $client->authMode() === 'session' ? $client->session()?->path : null;

			if ($own !== null && $client->logout()) {
				$own = null;
			}
		}

		// Phase 2 read-only IPMI fallback when explicitly enabled on the BMC
		// and Redfish is unavailable (never on rejected credentials or refused addresses).
		if ($failure !== null && $bmc->ipmiFallback && $this->ipmi !== null && self::ipmiFallbackEligible($failure)) {
			try {
				$obs        = $this->ipmi->collect($bmc, $credential->username, $password, $redactor, $failed);
				// Many BMCs never answer the optional queries. A failed one
				// only hides members when the BMC is known to have some.
				$unread     = array_intersect($failed, $this->readings->memberKinds($bmc->id)) !== [];
				$obs->merge(Normalizer::node($obs, IpmiNormalizer::CHASSIS_ID, $unread, $unread ? $this->readings->nodeHealth($bmc->id) : null));
				$failure    = null;
				$retryAfter = 0;
				$complete   = !$unread;
				$authMode   = 'ipmi_lanplus';
				$generation = 'ipmi';
			} catch (ClientError $ipmiError) {
				$failure  = $ipmiError->class;
				$rejected = $rejected || $ipmiError->class === FailureClass::AuthRejected;
			} catch (\Throwable $ipmiThrowable) {
				Log::error(sprintf('BMC %d (%s): unexpected %s during IPMI fallback', $bmc->id, $bmc->name, $ipmiThrowable::class));
			}
		}

		$this->finish($bmc, $previous, $started, $t0, $failure, $retryAfter, $newPlan, $obs, $complete && $failure === null, $markStale, $client, [
			'auth_mode'     => $authMode,
			'pending'       => $oldPending || $ownPending,
			'session_uri'   => $own ?? $staleUri,
			'sessions_lost' => $lost,
			'rejected'      => $rejected ? $credential->revision : -1,
			'generation'    => $generation !== '' ? $generation : ($plan?->generation() ?? $previous->generation),
			'links'         => $newPlan === null ? $previous->linksRefused : $newPlan->linksRefused,
		]);

		if ($failure !== null) {
			Log::warning($redactor->clean(sprintf('BMC %d (%s): collection failed: %s', $bmc->id, $bmc->name, $failure->value)));
		}

		return $client->requests();
	}

	/**
	 * Seconds one request may take, connection included, with a margin.
	 */
	private function requestReserve(): int {
		return $this->settings->requestTimeout + 5;
	}

	/**
	 * Whether a failed session POST is known not to have created a session:
	 * the BMC answered with a status, or the request never left.
	 */
	private static function definitive(ClientError $e): bool {
		return $e->class !== FailureClass::SessionLost && ($e->status > 0 || !$e->sent);
	}

	/**
	 * Whether a Redfish failure may fall back to read-only IPMI.
	 */
	private static function ipmiFallbackEligible(FailureClass $failure): bool {
		return !in_array($failure, [
			FailureClass::AuthRejected,
			FailureClass::CredentialUnavailable,
			FailureClass::AddressRefused,
			FailureClass::OperationRefused,
			FailureClass::Deadline,
		], true);
	}

	/**
	 * Whether members come from this target. The others hold readings of a
	 * supply or a chassis, and no health.
	 */
	private static function holdsMembers(Target $target): bool {
		return !in_array($target->kind, [Target::PSU_METRICS, Target::ENVIRONMENT], true);
	}

	/**
	 * @return array{0: Observation, 1: bool, 2: bool, 3: ?ClientError, 4: bool} readings, rediscover, complete, stopping error, a member's health may be missing
	 */
	private function readTargets(RedfishClient $client, DiscoveryPlan $plan, Endpoint $endpoint, ?DiscoveryPlan $cachedPlan): array {
		$obs        = new Observation();
		$rediscover = false;
		$complete   = true;
		$unread     = false;
		$psuMetrics = [];
		$psuCounts  = $plan->psuKeyCounts();

		foreach ($plan->targets as $i => $target) {
			if ($target->kind === Target::PSU) {
				$key = Member::key($target->chassis, 'psu', $target->member);

				if ($key === null || ($psuCounts[$key] ?? 0) !== 1) {
					continue;
				}
			}

			$pending = false;
			// Discovery lists each supply before its metrics. A cached path
			// may still answer after that supply was removed or replaced.
			if ($target->kind === Target::PSU_METRICS) {
				$key  = Member::key($target->chassis, 'psu', $target->member);
				$link = $psuMetrics[$target->chassis][$target->member] ?? null;

				if ($link === null || $key === null) {
					continue;
				}

				if ($link !== $target->path) {
					Normalizer::clearPsuWatts($obs, $key);
					$rediscover = true;
					$complete   = false;

					continue;
				}

				$pending = $target->supplies('psu_watts');

				if ($pending && $plan !== $cachedPlan) {
					// Discovery already tried this endpoint. Only a confirmed
					// match lets the previous sample keep its original age.
					if (!$cachedPlan?->hasPsuMetrics($target)) {
						Normalizer::clearPsuWatts($obs, $key);
					}

					continue;
				}
			}

			try {
				$resource = $client->get($target->path);
			} catch (ClientError $e) {
				if ($pending && $e->class === FailureClass::NotFound) {
					continue;
				}

				$complete = false;

				if (in_array($e->class, self::STOP, true)) {
					$left = array_filter(array_slice($plan->targets, $i), self::holdsMembers(...));

					return [$obs, $rediscover, false, $e, $unread || $left !== []];
				}

				// Gone, unreadable, or redirected away: the plan is out of date.
				$rediscover = true;
				$unread     = $unread || self::holdsMembers($target);

				continue;
			}

			if (($target->id !== '' && ($resource['Id'] ?? null) !== $target->id) || ($target->type !== '' && ServiceRoot::type($resource) !== $target->type)) {
				$complete   = false;
				$rediscover = true;
				$unread     = $unread || self::holdsMembers($target);

				continue;
			}

			if ($target->kind === Target::PSU && !Normalizer::status($resource['Status'] ?? null)['absent']) {
				$link = Link::path(Link::of($resource, 'Metrics'), $endpoint);
				$psuMetrics[$target->chassis][$target->member] = $link;

				// Normalize an unusable link like a missing one on cached plans.
				if ($link === null) {
					unset($resource['Metrics']);
				}

				// A formerly empty slot now advertises its own measurements.
				if ($link !== null && $target->supplies('psu_watts')) {
					$rediscover = true;
					$complete   = false;
				}
			}

			$obs->merge(Normalizer::normalize($target, $resource, $plan->family));
		}

		return [$obs, $rediscover, $complete, null, $unread];
	}

	/**
	 * @param array{auth_mode?: string, pending?: bool, session_uri?: string, sessions_lost?: int, rejected?: int, generation?: string, links?: int} $state
	 */
	private function finish(Bmc $bmc, BmcHealth $previous, int $started, float $t0, ?FailureClass $failure, int $retryAfter, ?DiscoveryPlan $plan, ?Observation $obs, bool $complete, bool $markStale, ?RedfishClient $client, array $state): void {
		$now      = $this->clock->now();
		$failures = $failure === null ? 0 : $previous->failures + 1;
		$rejected = $state['rejected'] ?? -1;

		// A failure that needs an operator is held by its own rule, not by
		// backoff, so fixing it takes effect on the next run.
		$backoff = $failure === null || $failure->needsOperator() ? 0 : $now + self::backoff($this->settings->collectInterval, $failures, $retryAfter);

		$health = new BmcHealth(
			bmcId: $bmc->id,
			runStarted: $started,
			runFinished: $now,
			runDuration: microtime(true) - $t0,
			reachability: $failure === null ? Reachability::Reachable : $failure->reachability(),
			failure: $failure,
			lastSuccess: $failure === null ? $now : $previous->lastSuccess,
			generation: $state['generation'] ?? $previous->generation,
			authMode: $state['auth_mode'] ?? '',
			requests: $client?->requests() ?? 0,
			latencyMs: $client?->meanLatencyMs() ?? 0.0,
			failures: $failures,
			backoffUntil: $backoff,
			authCredentialId: $rejected >= 0 ? $bmc->credentialId : 0,
			authRevision: $rejected >= 0 ? $rejected : 0,
			sessionPending: $state['pending'] ?? $previous->sessionPending,
			sessionsLost: $state['sessions_lost'] ?? $previous->sessionsLost,
			linksRefused: $state['links'] ?? $previous->linksRefused,
			sessionUri: $state['session_uri'] ?? $previous->sessionUri,
		);

		if (!$this->readings->commit($bmc->id, $this->holder, $now, $health, $plan, $obs, $complete, $markStale)) {
			Log::warning(sprintf('BMC %d: results were not written because the lease was lost or the database refused them', $bmc->id));

			return;
		}

		if ($this->mainReadings !== null && $bmc->pollerId > Bmc::MAIN_POLLER) {
			try {
				if (!$this->mainReadings->mirrorFromRemote($bmc->id, $bmc->pollerId, $now, $health, $plan, $obs, $complete, $markStale)) {
					Log::warning(sprintf('BMC %d: remote readings could not be mirrored to the main database', $bmc->id));
				}
			} catch (\Throwable) {
				Log::warning(sprintf('BMC %d: main database unavailable while mirroring remote readings', $bmc->id));
			}
		}
	}
}
