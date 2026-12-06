<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\BackgroundJob\SyncUserJob;
use OCA\Habitica\Db\Activity;
use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Tasks\TaskListStore;
use OCA\Habitica\Util\Json;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Pushes one changed task to Habitica while the request that changed it is still running (ADR 0009).
 * It never waits on Habitica: whatever it can't finish right away becomes a queued full sync.
 */
class TaskPusher {
	public function __construct(
		private SyncedListMapper $syncedLists,
		private LinkMapper $links,
		private TaskListStore $taskLists,
		private CredentialStore $credentials,
		private HabiticaClient $habitica,
		private PairSync $pairs,
		private UserPreferences $preferences,
		private ActivityLog $activity,
		private ILockingProvider $locking,
		private IJobList $jobs,
		private LoggerInterface $logger,
		private IDBConnection $db,
	) {
	}

	/**
	 * @param bool $removed The task was deleted or moved to the trash
	 */
	public function push(int $calendarId, string $objectUri, bool $removed): void {
		foreach ($this->syncedLists->findForCalendar($calendarId) as $list) {
			if ($list->getFirstSyncedAt() !== null && !SyncGuard::isSyncing($list->getUserId())) {
				$this->pushFor($list, $objectUri, $removed);
			}
		}
	}

	private function pushFor(SyncedList $list, string $objectUri, bool $removed): void {
		$uid = $list->getUserId();
		$credentials = $this->credentials->get($uid);
		if ($credentials === null) {
			return;
		}

		$lockPath = 'habitica/sync/' . $uid;
		try {
			$this->locking->acquireLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE, 'Habitica sync for ' . $uid);
		} catch (LockedException) {
			$this->queueFullSync($uid);
			return;
		}

		SyncGuard::enter($uid);
		// The task's own save is still in its transaction; a savepoint keeps a failure here from
		// taking the save down with it.
		$this->db->beginTransaction();
		try {
			$this->pushChange($list, $uid, $credentials, $objectUri, $removed);
			$this->db->commit();
		} catch (\Exception $e) {
			$this->db->rollBack();
			$this->logger->info('Could not push a task change to Habitica right away; a full sync is queued', ['uid' => $uid, 'exception' => $e]);
			$this->queueFullSync($uid);
		} finally {
			SyncGuard::leave($uid);
			$this->locking->releaseLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * @throws \Exception
	 */
	private function pushChange(SyncedList $list, string $uid, Credentials $credentials, string $objectUri, bool $removed): void {
		$habitica = $this->habitica->withoutWaiting();
		$this->pairs->beginPass($uid, $habitica, $credentials);
		$result = new SyncResult();
		$calendarId = $list->getCalendarId();
		$tz = $this->preferences->timezone($uid);
		$difficulty = $this->preferences->difficultyMap($uid);
		$listTasks = Subtasks::withOutlines($this->taskLists->tasks($calendarId, $tz, $difficulty));
		$subtasks = new Subtasks($listTasks);
		$data = $removed ? null : $this->taskLists->taskData($calendarId, $objectUri);
		$task = $data !== null ? TaskMapper::fromVTodo($calendarId, $objectUri, $data, time(), $tz, $difficulty) : null;
		$link = $this->links->findForTask($uid, $calendarId, $objectUri);
		// Changes to a Recurring Task reach its Daily through the full sync.
		if ($link?->isDaily() === true) {
			return;
		}

		if ($link?->isChecklistItem() === true || ($link === null && $task?->isSubtask() === true)) {
			$this->pushParent($habitica, $credentials, $uid, $link, $task, $listTasks, $subtasks, $result);
			return;
		}
		if ($task !== null) {
			$task = $task->withFields($task->fields->withOutline($subtasks->outline($task->uid)));
		}

		if ($link === null) {
			$listTagId = $list->getListTagId();
			if ($task === null || $listTagId === null || !$task->isOpen() || $task->isSubtask() || $task->fields->title === '') {
				return;
			}
			// While Dailies sync, a Recurring Task gets a Daily from the full sync, never a To-Do.
			if ($task->recurring && $this->preferences->dailies($uid)) {
				$this->queueFullSync($uid);
				return;
			}
			// A To-Do may already exist for this task under its alias, if linking it failed before.
			$existing = $habitica->getTodo($credentials, TaskMapper::alias($task->uid));
			if ($existing !== null) {
				$this->pairs->link($uid, $calendarId, $objectUri, $task->uid, Json::stringAt($existing, 'id') ?? '', $this->pairs->todoFields($uid, $existing));
				return;
			}
			$new = $this->pairs->newTodo($uid, $task, $listTagId);
			$created = $habitica->createTodo($credentials, $new['todo']);
			$newLink = $this->pairs->link($uid, $calendarId, $objectUri, $task->uid, Json::stringAt($created, 'id') ?? '', $task->fields, $new['appReminder']);
			$this->activity->record($uid, Activity::ADDED_TO_HABITICA, $task->fields->title);
			$this->pairs->syncChecklist($habitica, $credentials, $newLink, $subtasks->children($task->uid), $created, $result);
			return;
		}

		$todo = $habitica->getTodo($credentials, $link->getHabiticaId());
		if ($task === null || $todo === null) {
			if ($this->taskLists->exists($calendarId)) {
				$this->pairs->delete($habitica, $credentials, $link, $task, $todo, $result);
			}
			return;
		}
		$this->pairs->merge($habitica, $credentials, $link, $task, $todo, $result, $subtasks, $this->links->findForParent($uid, $link->getHabiticaId()));
	}

	/**
	 * A Subtask changed: sync the checklist and outline of the top-level task it belongs to.
	 *
	 * @param list<NextcloudTask> $listTasks Every task of the task list, with outlines
	 * @throws \Exception
	 */
	private function pushParent(HabiticaClient $habitica, Credentials $credentials, string $uid, ?Link $link, ?NextcloudTask $task, array $listTasks, Subtasks $subtasks, SyncResult $result): void {
		$byUid = [];
		foreach ($listTasks as $candidate) {
			$byUid[$candidate->uid] = $candidate;
		}

		$root = null;
		if ($task !== null) {
			$root = $byUid[$task->uid] ?? $task;
			$seen = [];
			while ($root->parentUid !== null && isset($byUid[$root->parentUid]) && !isset($seen[$root->uid])) {
				$seen[$root->uid] = true;
				$root = $byUid[$root->parentUid];
			}
			$rootLink = $this->links->findForTask($uid, $root->calendarId, $root->objectUri);
		} else {
			$parentId = $link?->getParentId();
			$rootLink = $parentId !== null ? $this->links->findForTodo($uid, $parentId) : null;
			foreach ($listTasks as $candidate) {
				if ($rootLink !== null && $candidate->objectUri === $rootLink->getObjectUri()) {
					$root = $candidate;
				}
			}
		}
		if ($root === null || $rootLink === null || $rootLink->isChecklistItem() || $rootLink->isDaily()) {
			return;
		}

		$todo = $habitica->getTodo($credentials, $rootLink->getHabiticaId());
		if ($todo !== null) {
			$this->pairs->merge($habitica, $credentials, $rootLink, $root, $todo, $result, $subtasks, $this->links->findForParent($uid, $rootLink->getHabiticaId()));
		}
	}

	private function queueFullSync(string $uid): void {
		$argument = ['uid' => $uid];
		if (!$this->jobs->has(SyncUserJob::class, $argument)) {
			$this->jobs->add(SyncUserJob::class, $argument);
		}
	}
}
