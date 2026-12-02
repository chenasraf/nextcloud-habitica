<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\BackgroundJob;

use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Sync\SyncRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Reconcile: syncs every user with Synced Lists on a schedule, so changes reach the other side
 * even when no webhook arrives — a server Habitica can't reach, or a webhook that went missing.
 *
 * @psalm-api
 */
class ReconcileJob extends TimedJob {
	public const INTERVAL_SECONDS = 20 * 60;

	public function __construct(
		ITimeFactory $time,
		private SyncedListMapper $syncedLists,
		private SyncRunner $runner,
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
		foreach ($this->syncedLists->findUserIds() as $uid) {
			try {
				$this->runner->run($uid);
			} catch (NotConnectedException) {
				// Lists outlive a credential that could not be read; nothing to sync until reconnected.
			} catch (\Exception $e) {
				// SyncRunner records the failure for the dashboard; one user's failure must not
				// stop everyone else's sync.
				$this->logger->info('Habitica reconcile failed for a user', ['uid' => $uid, 'exception' => $e]);
			}
		}
	}
}
