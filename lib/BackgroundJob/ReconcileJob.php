<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\BackgroundJob;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Service\WebhookService;
use OCA\Habitica\Sync\SyncRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Reconcile: syncs every user with Synced Lists on a schedule, so changes reach the other side
 * even when no webhook arrives — a server Habitica can't reach, or a webhook that went missing —
 * and puts each user's webhook back when it is gone or switched off.
 *
 * Habitica asks background scripts to leave 30 seconds between calls, which makes one user's
 * Reconcile take minutes. So the job wakes often, takes the users who are due, longest-waiting
 * first, and leaves the rest for its next run once it has spent its time budget, rather than
 * holding up the server's other background jobs.
 *
 * @psalm-api
 */
class ReconcileJob extends TimedJob {
	public const INTERVAL_SECONDS = 5 * 60;
	/** How long a user goes without a full sync before Reconcile syncs them. */
	public const USER_INTERVAL_SECONDS = 20 * 60;
	public const REQUEST_SPACING_SECONDS = 30;
	/** Once a run has taken this long, it starts no further user. */
	public const RUN_BUDGET_SECONDS = 4 * 60;

	private const KEY_LAST_RECONCILE = 'last_reconcile_at';

	public function __construct(
		ITimeFactory $time,
		private SyncedListMapper $syncedLists,
		private SyncRunner $runner,
		private CredentialStore $credentials,
		private WebhookService $webhooks,
		private HabiticaClient $habitica,
		private IConfig $config,
		private ActivityLog $activity,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(self::INTERVAL_SECONDS);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	/**
	 * @param mixed $argument
	 */
	protected function run($argument): void {
		$this->activity->prune();
		$startedAt = $this->time->getTime();
		$this->habitica->spaceRequests(self::REQUEST_SPACING_SECONDS);
		try {
			foreach ($this->dueUsers() as $uid) {
				if ($this->time->getTime() - $startedAt >= self::RUN_BUDGET_SECONDS) {
					break;
				}
				$this->reconcile($uid);
			}
		} finally {
			$this->habitica->spaceRequests(0);
		}
	}

	/**
	 * Users whose last sync, or last Reconcile attempt, is at least {@see USER_INTERVAL_SECONDS}
	 * old, longest-waiting first. Counting attempts keeps a user whose sync keeps failing from being
	 * retried on every run.
	 *
	 * @return list<string>
	 */
	private function dueUsers(): array {
		$now = $this->time->getTime();
		$due = [];
		foreach ($this->syncedLists->findUserIds() as $uid) {
			$last = max(
				(int)$this->config->getUserValue($uid, Application::APP_ID, self::KEY_LAST_RECONCILE, '0'),
				$this->runner->lastSyncAt($uid) ?? 0,
			);
			if ($now - $last >= self::USER_INTERVAL_SECONDS) {
				$due[] = ['uid' => $uid, 'last' => $last];
			}
		}
		usort($due, fn (array $a, array $b) => $a['last'] <=> $b['last']);
		return array_column($due, 'uid');
	}

	private function reconcile(string $uid): void {
		$credentials = $this->credentials->get($uid);
		if ($credentials === null) {
			return;
		}
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_LAST_RECONCILE, (string)$this->time->getTime());
		try {
			$this->webhooks->ensure($uid, $credentials);
		} catch (\Exception $e) {
			$this->webhooks->markMissing($uid);
			$this->logger->info('Could not check the Habitica webhook for a user', ['uid' => $uid, 'exception' => $e]);
		}
		try {
			$this->runner->run($uid);
			$this->runner->tidyTags($uid);
		} catch (NotConnectedException) {
			// Lists outlive a credential that could not be read; nothing to sync until reconnected.
		} catch (\Exception $e) {
			// SyncRunner records the failure for the Sync page; one user's failure must not
			// stop everyone else's sync.
			$this->logger->info('Habitica reconcile failed for a user', ['uid' => $uid, 'exception' => $e]);
		}
	}
}
