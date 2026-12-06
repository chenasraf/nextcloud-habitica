<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Db\Activity;
use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Tasks\NextcloudTask;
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
	private const KEY_LAST_ERROR = 'last_sync_error';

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
		private PairSync $pairs,
		private UserPreferences $preferences,
		private ActivityLog $activity,
		private LoggerInterface $logger,
		private DailySync $dailies,
	) {
	}

	/**
	 * Synced Lists that have never synced are left alone until their First Sync is confirmed; pass
	 * $confirmFirstSync to link the pairs {@see preview()} found and start syncing them.
	 *
	 * @throws NotConnectedException
	 * @throws InvalidCredentialsException Habitica rejected the stored credentials
	 * @throws HabiticaException Habitica could not be read at all
	 */
	public function run(string $uid, bool $confirmFirstSync = false): SyncResult {
		$credentials = $this->credentials->get($uid) ?? throw new NotConnectedException();

		$lockPath = 'habitica/sync/' . $uid;
		try {
			$this->locking->acquireLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE, 'Habitica sync for ' . $uid);
		} catch (LockedException) {
			return SyncResult::alreadyRunning();
		}

		SyncGuard::enter($uid);
		try {
			$result = $this->sync($uid, $credentials, $confirmFirstSync);
			foreach ($result->errors as $error) {
				$this->activity->record($uid, Activity::FAILED, $error);
			}
			$this->config->setUserValue($uid, Application::APP_ID, self::KEY_LAST_SYNC, (string)$this->timeFactory->getTime());
			$this->config->deleteUserValue($uid, Application::APP_ID, self::KEY_LAST_ERROR);
			return $result;
		} catch (\Exception $e) {
			$this->recordError($uid, $e);
			throw $e;
		} finally {
			SyncGuard::leave($uid);
			$this->locking->releaseLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Forget how the user's tasks pair with Habitica, without touching either side, and put every
	 * Synced List back to awaiting its First Sync. Its review then shows how they will pair again,
	 * and nothing syncs until the user confirms it; items the app made find their tasks by alias.
	 *
	 * @return int|null How many Links were removed, or null while a sync is running
	 */
	public function resetLinks(string $uid): ?int {
		$lockPath = 'habitica/sync/' . $uid;
		try {
			$this->locking->acquireLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE, 'Habitica sync for ' . $uid);
		} catch (LockedException) {
			return null;
		}
		try {
			$removed = count($this->links->findForUser($uid));
			$this->links->deleteForUser($uid);
			foreach ($this->syncedLists->findForUser($uid) as $list) {
				$list->setFirstSyncedAt(null);
				$this->syncedLists->update($list);
			}
			return $removed;
		} finally {
			$this->locking->releaseLock($lockPath, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Remove the Habitica tags the app created for Categories that no To-Do uses any more.
	 *
	 * @return int How many were removed
	 * @throws HabiticaException
	 */
	public function tidyTags(string $uid): int {
		$credentials = $this->credentials->get($uid);
		if ($credentials === null) {
			return 0;
		}
		$todos = [...$this->habitica->listTodos($credentials), ...$this->habitica->listCompletedTodos($credentials)];
		return $this->pairs->cleanUpTags($uid, $this->habitica, $credentials, $todos);
	}

	public function lastSyncAt(string $uid): ?int {
		$value = $this->config->getUserValue($uid, Application::APP_ID, self::KEY_LAST_SYNC);
		return $value !== '' ? (int)$value : null;
	}

	/**
	 * Why the most recent sync failed, until one succeeds again. The reason is a code, since a
	 * background sync has no language to phrase it in.
	 *
	 * @return array{code: 'invalid_credentials'|'rate_limited'|'unreachable'|'failed', at: int}|null
	 */
	public function lastError(string $uid): ?array {
		$stored = Json::asArray(json_decode($this->config->getUserValue($uid, Application::APP_ID, self::KEY_LAST_ERROR), true));
		$code = Json::stringAt($stored, 'code');
		$at = Json::intAt($stored, 'at');
		if (!in_array($code, ['invalid_credentials', 'rate_limited', 'unreachable', 'failed'], true) || $at === null) {
			return null;
		}
		return ['code' => $code, 'at' => $at];
	}

	private function recordError(string $uid, \Exception $e): void {
		$code = match (true) {
			$e instanceof InvalidCredentialsException => 'invalid_credentials',
			$e instanceof HabiticaException && $e->getCode() === 429 => 'rate_limited',
			$e instanceof HabiticaException => 'unreachable',
			default => 'failed',
		};
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_LAST_ERROR, json_encode(['code' => $code, 'at' => $this->timeFactory->getTime()], JSON_THROW_ON_ERROR));
	}

	/**
	 * What confirming the First Sync of the user's pending Synced Lists would do.
	 *
	 * @throws NotConnectedException
	 * @throws HabiticaException
	 */
	public function preview(string $uid): FirstSyncPlan {
		$credentials = $this->credentials->get($uid) ?? throw new NotConnectedException();
		$lists = $this->syncedLists->findForUser($uid);
		if (!self::hasPending($lists)) {
			return new FirstSyncPlan([], [], []);
		}
		return $this->plan($uid, new SyncState($lists, $this->openTodos($credentials), $this->links->findForUser($uid)));
	}

	/**
	 * @param list<SyncedList> $lists
	 */
	private static function hasPending(array $lists): bool {
		foreach ($lists as $list) {
			if ($list->getFirstSyncedAt() === null) {
				return true;
			}
		}
		return false;
	}

	private function plan(string $uid, SyncState $state): FirstSyncPlan {
		$tz = $this->preferences->timezone($uid);
		$tasks = [];
		foreach ($state->lists as $list) {
			if ($state->isActive($list)) {
				continue;
			}
			foreach ($this->taskLists->tasks($list->getCalendarId(), $tz, $this->preferences->difficultyMap($uid)) as $task) {
				if ($state->linkForTask($task->calendarId, $task->objectUri) === null) {
					$tasks[] = $task;
				}
			}
		}
		$todos = array_filter($state->todos, fn (string|int $id): bool => $state->linkForTodo($id) === null, ARRAY_FILTER_USE_KEY);
		return FirstSyncPlanner::plan($state->lists, $tasks, $todos);
	}

	/**
	 * @return array<string, array<array-key, mixed>> by Habitica ID
	 */
	private function openTodos(Credentials $credentials): array {
		$todos = [];
		foreach ($this->habitica->listTodos($credentials) as $todo) {
			$id = Json::stringAt($todo, 'id');
			if ($id !== null) {
				$todos[$id] = $todo;
			}
		}
		return $todos;
	}

	private function sync(string $uid, Credentials $credentials, bool $confirmFirstSync): SyncResult {
		$result = new SyncResult();
		$lists = $this->syncedLists->findForUser($uid);
		if ($lists === []) {
			return $result;
		}

		$tz = $this->preferences->timezone($uid);
		$this->pairs->beginPass($uid, $this->habitica, $credentials);
		$state = new SyncState($lists, $this->openTodos($credentials), $this->links->findForUser($uid));
		if ($confirmFirstSync && self::hasPending($lists)) {
			$this->confirmFirstSync($uid, $state, $result);
		}
		$tasks = [];
		$subtasks = [];
		foreach ($state->lists as $list) {
			if ($state->isActive($list)) {
				$listTasks = Subtasks::withOutlines($this->taskLists->tasks($list->getCalendarId(), $tz, $this->preferences->difficultyMap($uid)));
				$subtasks[$list->getCalendarId()] = new Subtasks($listTasks);
				array_push($tasks, ...$listTasks);
			}
		}

		// Dailies go first so a Recurring Task they link is not given a To-Do of its own.
		$dailies = $this->preferences->dailies($uid);
		if ($dailies) {
			try {
				$this->dailies->pass($uid, $this->habitica, $credentials, $state, $tasks, $subtasks, $result);
			} catch (InvalidCredentialsException $e) {
				throw $e;
			} catch (\Exception $e) {
				$this->logger->warning('Could not sync Habitica Dailies', ['uid' => $uid, 'exception' => $e]);
				$result->fail('Dailies: ' . $e->getMessage());
			}
		}
		$this->pushNewTasks($uid, $credentials, $state, $tasks, $subtasks, $result, $dailies);
		$this->pullTodos($uid, $credentials, $state, $result);
		$this->mergeLinked($uid, $credentials, $state, $tasks, $subtasks, $result);

		return $result;
	}

	/**
	 * What turning on Dailies sync would do now.
	 *
	 * @throws NotConnectedException
	 * @throws HabiticaException
	 */
	public function previewDailies(string $uid): DailyPlan {
		$credentials = $this->credentials->get($uid) ?? throw new NotConnectedException();
		$lists = $this->syncedLists->findForUser($uid);
		$state = new SyncState($lists, [], $this->links->findForUser($uid));
		$tz = $this->preferences->timezone($uid);
		$tasks = [];
		foreach ($lists as $list) {
			if ($state->isActive($list)) {
				array_push($tasks, ...$this->taskLists->tasks($list->getCalendarId(), $tz, $this->preferences->difficultyMap($uid)));
			}
		}
		return $this->dailies->plan($this->habitica, $credentials, $state, $tasks);
	}

	/**
	 * Bring every linked pair in step, field by field (ADR 0003). Completing a task scores its
	 * To-Do; completing a To-Do completes its task. When one side of a pair is gone, the deletion
	 * rules of ADR 0004 apply.
	 *
	 * @param list<NextcloudTask> $tasks Every task in the active Synced Lists
	 * @param array<int, Subtasks> $subtasks By task list
	 */
	private function mergeLinked(string $uid, Credentials $credentials, SyncState $state, array $tasks, array $subtasks, SyncResult $result): void {
		$byKey = [];
		foreach ($tasks as $task) {
			$byKey[$task->calendarId . '/' . $task->objectUri] = $task;
		}

		/** @var array<int, bool> $listExists */
		$listExists = [];
		$completed = null;
		foreach ($state->existingLinks() as $link) {
			$calendarId = $link->getCalendarId();
			// Only a list that syncs and still exists can tell that one of its tasks was deleted;
			// a list that was removed or stopped syncing must not take its To-Dos with it.
			if (!$state->isActiveCalendar($calendarId)) {
				continue;
			}
			$listExists[$calendarId] ??= $this->taskLists->exists($calendarId);
			if (!$listExists[$calendarId]) {
				continue;
			}

			$task = $byKey[$calendarId . '/' . $link->getObjectUri()] ?? null;
			$todo = $state->todos[$link->getHabiticaId()] ?? null;
			if ($todo === null) {
				$completed ??= $this->completedTodos($credentials);
				$todo = $completed[$link->getHabiticaId()] ?? null;
			}

			try {
				if ($todo === null) {
					// Habitica only lists recent completions, so ask for the To-Do itself before
					// deciding it is gone.
					$todo = $this->habitica->getTodo($credentials, $link->getHabiticaId());
				}
				if ($task === null || $todo === null) {
					$this->pairs->delete($this->habitica, $credentials, $link, $task, $todo, $result);
				} else {
					$this->pairs->merge($this->habitica, $credentials, $link, $task, $todo, $result, $subtasks[$calendarId] ?? null, $state->itemLinks($link->getHabiticaId()));
				}
			} catch (InvalidCredentialsException $e) {
				throw $e;
			} catch (\Exception $e) {
				$this->logger->warning('Could not sync a task with its To-Do', ['uid' => $uid, 'exception' => $e]);
				$result->fail(($task?->fields->title ?? Json::stringAt($todo ?? [], 'text') ?? '') . ': ' . $e->getMessage());
			}
		}
	}

	/**
	 * @return array<string, array<array-key, mixed>> by Habitica ID
	 */
	private function completedTodos(Credentials $credentials): array {
		$todos = [];
		foreach ($this->habitica->listCompletedTodos($credentials) as $todo) {
			$id = Json::stringAt($todo, 'id');
			if ($id !== null) {
				$todos[$id] = $todo;
			}
		}
		return $todos;
	}

	/**
	 * Link the pairs the First Sync found and start syncing the pending lists; the regular passes
	 * that follow create everything else the preview listed.
	 */
	private function confirmFirstSync(string $uid, SyncState $state, SyncResult $result): void {
		$plan = $this->plan($uid, $state);
		foreach ($plan->matches as $match) {
			$task = $match['task'];
			$todo = $state->todos[$match['todoId']] ?? [];
			$state->addLink($this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, $match['todoId'], $this->pairs->todoFields($uid, $todo)));
			$result->linked++;
		}
		$now = $this->timeFactory->getTime();
		foreach ($state->lists as $list) {
			if (!$state->isActive($list)) {
				$list->setFirstSyncedAt($now);
				$this->syncedLists->update($list);
			}
		}
	}

	/**
	 * Every open task without a Link gets a To-Do, tagged with its Synced List's List Tag.
	 *
	 * @param list<NextcloudTask> $tasks Every task in the active Synced Lists
	 * @param array<int, Subtasks> $subtasks By task list
	 * @param bool $dailies Whether Dailies sync, so a Recurring Task is a Daily's and never a To-Do's
	 */
	private function pushNewTasks(string $uid, Credentials $credentials, SyncState $state, array $tasks, array $subtasks, SyncResult $result, bool $dailies): void {
		$tagByCalendar = [];
		foreach ($state->lists as $list) {
			$tagByCalendar[$list->getCalendarId()] = $list->getListTagId();
		}

		foreach ($tasks as $task) {
			$listTagId = $tagByCalendar[$task->calendarId] ?? null;
			if ($listTagId === null || !$task->isOpen() || $task->isSubtask() || $task->fields->title === '' || ($dailies && $task->recurring)) {
				continue;
			}
			if ($state->linkForTask($task->calendarId, $task->objectUri) !== null) {
				continue;
			}

			$existing = $state->todoByAlias(TaskMapper::alias($task->uid));
			if ($existing !== null) {
				$link = $this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, Json::stringAt($existing, 'id') ?? '', $this->pairs->todoFields($uid, $existing));
				$state->addLink($link);
				$result->linked++;
				$this->syncChecklist($uid, $credentials, $link, $subtasks[$task->calendarId] ?? null, $task, $existing, $result);
				continue;
			}

			$new = $this->pairs->newTodo($uid, $task, $listTagId);
			try {
				$created = $this->habitica->createTodo($credentials, $new['todo']);
			} catch (InvalidCredentialsException $e) {
				throw $e;
			} catch (HabiticaException $e) {
				$this->logger->warning('Could not create a Habitica To-Do for a task', ['uid' => $uid, 'exception' => $e]);
				$result->fail($task->fields->title . ': ' . $e->getMessage());
				continue;
			}
			$link = $this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, Json::stringAt($created, 'id') ?? '', $task->fields, $new['appReminder']);
			$state->addLink($link);
			$result->createdInHabitica++;
			$this->activity->record($uid, Activity::ADDED_TO_HABITICA, $task->fields->title);
			$this->syncChecklist($uid, $credentials, $link, $subtasks[$task->calendarId] ?? null, $task, $created, $result);
		}
	}

	/**
	 * Every open To-Do without a Link gets a task in the Synced List its List Tag names, or in the
	 * Default List. A linked task whose To-Do now carries another Synced List's List Tag moves there.
	 */
	private function pullTodos(string $uid, Credentials $credentials, SyncState $state, SyncResult $result): void {
		foreach ($state->todos as $habiticaId => $todo) {
			$taggedList = $state->listForTags(TaskMapper::todoTags($todo));
			$link = $state->linkForTodo($habiticaId);

			if ($link !== null) {
				if ($taggedList !== null && $state->isActive($taggedList) && $taggedList->getCalendarId() !== $link->getCalendarId()) {
					$state->touch($link);
					if ($this->move($link, $taggedList, $result)) {
						$this->activity->record($uid, Activity::MOVED, Json::stringAt($todo, 'text') ?? '');
					}
				}
				continue;
			}

			// A To-Do created for a task carries our alias; without a Link its task is gone or no
			// longer synced, so it must not come back as a new task.
			$alias = Json::stringAt($todo, 'alias');
			if ($alias !== null && TaskMapper::isOwnAlias($alias)) {
				continue;
			}

			$fields = $this->pairs->todoFields($uid, $todo);
			// A To-Do belonging in a list whose First Sync isn't confirmed waits for it.
			$target = $taggedList ?? $state->defaultList();
			if ($target === null || !$state->isActive($target) || $fields->title === '') {
				continue;
			}

			$taskUid = $this->random->generate(32, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
			$objectUri = $taskUid . '.ics';
			$now = \DateTimeImmutable::createFromFormat('U', (string)$this->timeFactory->getTime()) ?: new \DateTimeImmutable();
			try {
				$this->taskLists->createTask($target->getCalendarId(), $objectUri, TaskMapper::newVTodo($fields, $taskUid, $now, $this->preferences->timezone($uid), $this->preferences->difficultyMap($uid)));
			} catch (\Exception $e) {
				$this->logger->warning('Could not create a task for a Habitica To-Do', ['uid' => $uid, 'exception' => $e]);
				$result->fail($fields->title . ': ' . $e->getMessage());
				continue;
			}
			$link = $this->pairs->link($uid, $target->getCalendarId(), $objectUri, $taskUid, (string)$habiticaId, $fields);
			$state->addLink($link);
			$result->createdInNextcloud++;
			$this->activity->record($uid, Activity::ADDED_FROM_HABITICA, $fields->title);
			$this->syncChecklist($uid, $credentials, $link, null, null, $todo, $result);
		}
	}

	/**
	 * Bring the checklist of a pair linked during this pass in step. A failure here leaves the pair
	 * linked, and the next pass tries again.
	 *
	 * @param array<array-key, mixed> $todo
	 */
	private function syncChecklist(string $uid, Credentials $credentials, Link $link, ?Subtasks $subtasks, ?NextcloudTask $task, array $todo, SyncResult $result): void {
		try {
			$children = $subtasks !== null && $task !== null ? $subtasks->children($task->uid) : [];
			$this->pairs->syncChecklist($this->habitica, $credentials, $link, $children, $todo, $result);
		} catch (InvalidCredentialsException $e) {
			throw $e;
		} catch (\Exception $e) {
			$this->logger->warning('Could not sync a checklist', ['uid' => $uid, 'exception' => $e]);
			$result->fail(($task?->fields->title ?? Json::stringAt($todo, 'text') ?? '') . ': ' . $e->getMessage());
		}
	}

	private function move(Link $link, SyncedList $target, SyncResult $result): bool {
		if (!$this->taskLists->moveTask($link->getCalendarId(), $target->getCalendarId(), $link->getObjectUri())) {
			return false;
		}
		$link->setCalendarId($target->getCalendarId());
		$link->setSyncedAt($this->timeFactory->getTime());
		$this->links->update($link);
		$result->moved++;
		return true;
	}
}
