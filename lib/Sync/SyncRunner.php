<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Tasks\TaskListStore;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Runs one sync pass for one user: loads both sides, links what belongs together, creates what is
 * missing on either side and keeps each task in the Synced List its To-Do's List Tag names.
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
		private ISecureRandom $random,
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

		$todos = [];
		foreach ($this->habitica->listTodos($credentials) as $todo) {
			$id = Json::stringAt($todo, 'id');
			if ($id !== null) {
				$todos[$id] = $todo;
			}
		}

		$state = new SyncState($lists, $todos, $this->links->findForUser($uid));
		$this->pushNewTasks($uid, $credentials, $state, $result);
		$this->pullTodos($uid, $state, $result);

		return $result;
	}

	/**
	 * Every open task without a Link gets a To-Do, tagged with its Synced List's List Tag.
	 */
	private function pushNewTasks(string $uid, Credentials $credentials, SyncState $state, SyncResult $result): void {
		foreach ($state->lists as $list) {
			$listTagId = $list->getListTagId();
			if ($listTagId === null) {
				continue;
			}
			foreach ($this->taskLists->tasks($list->getCalendarId()) as $task) {
				if (!$task->isOpen() || $task->isSubtask() || $task->fields->title === '') {
					continue;
				}
				if ($state->linkForTask($task->calendarId, $task->objectUri) !== null) {
					continue;
				}

				$existing = $state->todoByAlias(TaskMapper::alias($task->uid));
				if ($existing !== null) {
					$state->addLink($this->link($uid, $task->calendarId, $task->objectUri, $task->uid, Json::stringAt($existing, 'id') ?? '', $task->fields));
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
				$state->addLink($this->link($uid, $task->calendarId, $task->objectUri, $task->uid, Json::stringAt($created, 'id') ?? '', $task->fields));
				$result->createdInHabitica++;
			}
		}
	}

	/**
	 * Every open To-Do without a Link gets a task in the Synced List its List Tag names, or in the
	 * Default List. A linked task whose To-Do now carries another Synced List's List Tag moves there.
	 */
	private function pullTodos(string $uid, SyncState $state, SyncResult $result): void {
		foreach ($state->todos as $habiticaId => $todo) {
			$taggedList = $state->listForTags(self::tags($todo));
			$link = $state->linkForTodo($habiticaId);

			if ($link !== null) {
				if ($taggedList !== null && $taggedList->getCalendarId() !== $link->getCalendarId()) {
					$this->move($link, $taggedList, $result);
				}
				continue;
			}

			// A To-Do created for a task carries our alias; without a Link its task is gone or no
			// longer synced, so it must not come back as a new task.
			$alias = Json::stringAt($todo, 'alias');
			if ($alias !== null && TaskMapper::isOwnAlias($alias)) {
				continue;
			}

			$fields = TaskMapper::todoFields($todo);
			$target = $taggedList ?? $state->defaultList();
			if ($target === null || $fields->title === '') {
				continue;
			}

			$taskUid = $this->random->generate(32, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
			$objectUri = $taskUid . '.ics';
			$now = \DateTimeImmutable::createFromFormat('U', (string)$this->timeFactory->getTime()) ?: new \DateTimeImmutable();
			try {
				$this->taskLists->createTask($target->getCalendarId(), $objectUri, TaskMapper::newVTodo($fields, $taskUid, $now));
			} catch (\Exception $e) {
				$this->logger->warning('Could not create a task for a Habitica To-Do', ['uid' => $uid, 'exception' => $e]);
				$result->fail($fields->title . ': ' . $e->getMessage());
				continue;
			}
			$state->addLink($this->link($uid, $target->getCalendarId(), $objectUri, $taskUid, (string)$habiticaId, $fields));
			$result->createdInNextcloud++;
		}
	}

	private function move(Link $link, SyncedList $target, SyncResult $result): void {
		if (!$this->taskLists->moveTask($link->getCalendarId(), $target->getCalendarId(), $link->getObjectUri())) {
			return;
		}
		$link->setCalendarId($target->getCalendarId());
		$link->setSyncedAt($this->timeFactory->getTime());
		$this->links->update($link);
		$result->moved++;
	}

	/**
	 * @param array<array-key, mixed> $todo
	 * @return list<string>
	 */
	private static function tags(array $todo): array {
		$tags = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($todo['tags'] ?? null) as $tag) {
			if (is_string($tag)) {
				$tags[] = $tag;
			}
		}
		return $tags;
	}

	private function link(string $uid, int $calendarId, string $objectUri, string $taskUid, string $habiticaId, TaskFields $fields): Link {
		$now = $this->timeFactory->getTime();
		$link = new Link();
		$link->setUserId($uid);
		$link->setCalendarId($calendarId);
		$link->setObjectUri($objectUri);
		$link->setTaskUid($taskUid);
		$link->setHabiticaId($habiticaId);
		$link->setHabiticaType(Link::TYPE_TODO);
		$link->setBaselineHashes($fields->hashes());
		$link->setSyncedAt($now);
		$link->setCreatedAt($now);
		return $this->links->insert($link);
	}
}
