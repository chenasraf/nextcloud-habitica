<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\Db\Activity;
use OCA\Habitica\Db\ActivityMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * What sync did, for the user's Sync page. Recording never fails a sync.
 */
class ActivityLog {
	public const RETENTION_SECONDS = 30 * 24 * 60 * 60;

	public function __construct(
		private ActivityMapper $mapper,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param Activity::* $type
	 */
	public function record(string $uid, string $type, string $title, ?float $exp = null, ?float $gp = null, bool $levelUp = false): void {
		$activity = new Activity();
		$activity->setUserId($uid);
		$activity->setType($type);
		$activity->setTitle(mb_substr($title, 0, 255));
		$activity->setExp($exp);
		$activity->setGp($gp);
		$activity->setLevelUp($levelUp);
		$activity->setCreatedAt($this->timeFactory->getTime());
		try {
			$this->mapper->insert($activity);
		} catch (\Exception $e) {
			$this->logger->warning('Could not record Habitica sync activity', ['uid' => $uid, 'exception' => $e]);
		}
	}

	public function prune(): void {
		$this->mapper->deleteOlderThan($this->timeFactory->getTime() - self::RETENTION_SECONDS);
	}

	public function forget(string $uid): void {
		$this->mapper->deleteForUser($uid);
	}
}
