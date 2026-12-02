<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Tasks\TaskListStore;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Runs one sync pass for one user: loads both sides, links what belongs together and creates what
 * is missing.
 */
class SyncRunner {
	private const KEY_LAST_SYNC = 'last_sync_at';

	public function __construct(
		private CredentialStore $credentials,
		private SyncedListMapper $syncedLists,
		private LinkMapper $links,
		private TaskListStore $taskLists,
		private HabiticaClient $habitica,
		private ILockingProvider $locking,
		private IConfig $config,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws NotConnectedException
	 * @throws InvalidCredentialsException Habitica rejected the stored credentials
	 * @throws HabiticaException Habitica could not be read at all
	 */
	public function run(string $uid): SyncResult {
		$credentials = $this->credentials->get($uid) ?? throw new NotConnectedException();

		$lockPath = 'habitica/sync/' . $uid;
		try {
			$this->locking->acquireLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE, 'Habitica sync for ' . $uid);
		} catch (LockedException) {
			return SyncResult::alreadyRunning();
		}

		try {
			$result = $this->sync($uid, $credentials);
			$this->config->setUserValue($uid, Application::APP_ID, self::KEY_LAST_SYNC, (string)$this->timeFactory->getTime());
			return $result;
		} finally {
			$this->locking->releaseLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	public function lastSyncAt(string $uid): ?int {
		$value = $this->config->getUserValue($uid, Application::APP_ID, self::KEY_LAST_SYNC);
		return $value !== '' ? (int)$value : null;
	}

	private function sync(string $uid, Credentials $credentials): SyncResult {
		$result = new SyncResult();
		$lists = $this->syncedLists->findForUser($uid);
		if ($lists === []) {
			return $result;
		}

		$todosByAlias = [];
		foreach ($this->habitica->listTodos($credentials) as $todo) {
			$alias = Json::stringAt($todo, 'alias');
			$id = Json::stringAt($todo, 'id');
			if ($alias !== null && $id !== null) {
				$todosByAlias[$alias] = $todo;
			}
		}

		$linked = [];
		foreach ($this->links->findForUser($uid) as $link) {
			$linked[$link->getCalendarId() . '/' . $link->getObjectUri()] = true;
		}

		foreach ($lists as $list) {
			$listTagId = $list->getListTagId();
			if ($listTagId === null) {
				continue;
			}
			foreach ($this->taskLists->tasks($list->getCalendarId()) as $task) {
				if (!$task->isOpen() || $task->isSubtask() || $task->fields->title === '') {
					continue;
				}
				if (isset($linked[$task->calendarId . '/' . $task->objectUri])) {
					continue;
				}

				$existing = $todosByAlias[TaskMapper::alias($task->uid)] ?? null;
				if ($existing !== null) {
					$this->link($uid, $task, Json::stringAt($existing, 'id') ?? '', TaskMapper::todoFields($existing));
					$result->linked++;
					continue;
				}

				try {
					$created = $this->habitica->createTodo($credentials, TaskMapper::newTodo($task, $listTagId));
				} catch (InvalidCredentialsException $e) {
					throw $e;
				} catch (HabiticaException $e) {
					$this->logger->warning('Could not create a Habitica To-Do for a task', ['uid' => $uid, 'exception' => $e]);
					$result->fail($task->fields->title . ': ' . $e->getMessage());
					continue;
				}
				$this->link($uid, $task, Json::stringAt($created, 'id') ?? '', $task->fields);
				$result->createdInHabitica++;
			}
		}

		return $result;
	}

	private function link(string $uid, NextcloudTask $task, string $habiticaId, TaskFields $fields): void {
		$now = $this->timeFactory->getTime();
		$link = new Link();
		$link->setUserId($uid);
		$link->setCalendarId($task->calendarId);
		$link->setObjectUri($task->objectUri);
		$link->setTaskUid($task->uid);
		$link->setHabiticaId($habiticaId);
		$link->setHabiticaType(Link::TYPE_TODO);
		$link->setBaselineHashes($fields->hashes());
		$link->setSyncedAt($now);
		$link->setCreatedAt($now);
		$this->links->insert($link);
	}
}
