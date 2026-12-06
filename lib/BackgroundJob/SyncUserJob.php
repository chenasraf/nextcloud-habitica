<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\BackgroundJob;

use OCA\Habitica\Sync\SyncRunner;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * A full sync for one user, queued when a task change couldn't be pushed to Habitica right away.
 *
 * @psalm-api
 */
class SyncUserJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private SyncRunner $runner,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument
	 */
	protected function run($argument): void {
		$uid = Json::stringAt(Json::asArray($argument), 'uid');
		if ($uid === null) {
			return;
		}
		try {
			$this->runner->run($uid);
		} catch (\Exception $e) {
			// Recorded by SyncRunner for the Sync page; Reconcile tries again later.
			$this->logger->info('Queued Habitica sync failed', ['uid' => $uid, 'exception' => $e]);
		}
	}
}
