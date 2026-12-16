<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\Activity;
use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CharacterService;
use OCA\Habitica\Service\CreatedTags;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Tasks\TaskListStore;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * What sync does to one task and its To-Do: link them, merge them, or apply a deletion. Shared by
 * the full sync and the push of a single changed task.
 */
class PairSync {
	/** @var array<string, TagBook> by user, for the pass in progress */
	private array $tagBooks = [];
	/** @var array<string, array<array-key, mixed>|null> Habitica stats by user, as of the last score */
	private array $stats = [];

	public function __construct(
		private LinkMapper $links,
		private TaskListStore $taskLists,
		private UserPreferences $preferences,
		private SyncedListMapper $syncedLists,
		private CreatedTags $createdTags,
		private ActivityLog $activity,
		private ChecklistSync $checklist,
		private ITimeFactory $timeFactory,
		private CharacterService $characters,
	) {
	}

	/**
	 * Load the user's Habitica tags for the pass about to run, so Categories can be matched to them.
	 *
	 * @throws HabiticaException
	 */
	public function beginPass(string $uid, HabiticaClient $habitica, Credentials $credentials): void {
		unset($this->stats[$uid]);
		$listTagIds = [];
		foreach ($this->syncedLists->findForUser($uid) as $list) {
			$tagId = $list->getListTagId();
			if ($tagId !== null) {
				$listTagIds[] = $tagId;
			}
		}
		$this->tagBooks[$uid] = new TagBook(
			$habitica->listTags($credentials),
			$listTagIds,
			function (string $name) use ($uid, $habitica, $credentials): string {
				$id = $habitica->createTag($credentials, $name);
				$this->createdTags->add($uid, $id);
				return $id;
			},
		);
	}

	/**
	 * Remove the tags the app created for Categories that no To-Do uses any more. Tags the user
	 * made, and List Tags, are never touched.
	 *
	 * @param list<array<array-key, mixed>> $todos Every To-Do Habitica still lists, open and completed
	 * @throws HabiticaException
	 */
	public function cleanUpTags(string $uid, HabiticaClient $habitica, Credentials $credentials, array $todos): int {
		$used = [];
		foreach ($todos as $todo) {
			foreach (TaskMapper::todoTags($todo) as $id) {
				$used[$id] = true;
			}
		}
		foreach ($this->syncedLists->findForUser($uid) as $list) {
			$tagId = $list->getListTagId();
			if ($tagId !== null) {
				$used[$tagId] = true;
			}
		}

		$removed = 0;
		foreach ($this->createdTags->all($uid) as $id) {
			if (!isset($used[$id])) {
				$habitica->deleteTag($credentials, $id);
				$this->createdTags->remove($uid, $id);
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * @param Link::TYPE_TODO|Link::TYPE_DAILY $type
	 */
	public function link(string $uid, int $calendarId, string $objectUri, string $taskUid, string $habiticaId, TaskFields $fields, ?string $appReminder = null, string $type = Link::TYPE_TODO): Link {
		$now = $this->timeFactory->getTime();
		$link = new Link();
		$link->setUserId($uid);
		$link->setCalendarId($calendarId);
		$link->setObjectUri($objectUri);
		$link->setTaskUid($taskUid);
		$link->setHabiticaId($habiticaId);
		$link->setHabiticaType($type);
		$link->setBaselineHashes($fields->hashes());
		$link->setAppReminder($appReminder);
		$link->setSyncedAt($now);
		$link->setCreatedAt($now);
		return $this->links->insert($link);
	}

	/**
	 * The To-Do for a task that has none yet, with the List Tag of the list it is in.
	 *
	 * @return array{todo: array<string, mixed>, appReminder: string|null}
	 */
	public function newTodo(string $uid, NextcloudTask $task, string $listTagId): array {
		$appReminder = $this->appReminder($uid, $task, $task->fields);
		return [
			'todo' => TaskMapper::newTodo($task, $listTagId, $this->preferences->timezone($uid), $appReminder, $this->tagBooks[$uid] ?? null),
			'appReminder' => $appReminder,
		];
	}

	/**
	 * The new Daily for a Recurring Task, with the List Tag of the list it is in. Its Schedule and
	 * reminders are set separately.
	 *
	 * @return array<string, mixed>
	 */
	public function newDaily(string $uid, NextcloudTask $task, string $listTagId): array {
		$daily = TaskMapper::newTodo($task, $listTagId, $this->preferences->timezone($uid), null, $this->tagBooks[$uid] ?? null);
		unset($daily['type'], $daily['date'], $daily['reminders']);
		return $daily;
	}

	/**
	 * The Daily update for $fields.
	 *
	 * @param list<string> $fields
	 * @param array<array-key, mixed> $daily The Daily as it is
	 * @return array<string, mixed>
	 */
	public function dailyUpdate(string $uid, TaskFields $values, array $fields, array $daily): array {
		return TaskMapper::todoUpdate($values, $fields, $this->preferences->timezone($uid), $daily, null, $this->tagBooks[$uid] ?? null);
	}

	/**
	 * @param array<array-key, mixed> $todo
	 */
	public function todoFields(string $uid, array $todo, ?Link $link = null): TaskFields {
		return TaskMapper::todoFields($todo, $this->preferences->timezone($uid), $link?->getAppReminder(), $this->tagBooks[$uid] ?? null);
	}

	/**
	 * Bring one linked pair in step, field by field (ADR 0003). Completing a task scores its To-Do;
	 * completing a To-Do completes its task.
	 *
	 * @param array<array-key, mixed> $todo
	 * @param Subtasks|null $subtasks The task list's Subtasks, with the task's outline already among its
	 *                                fields; without them the checklist and the outline are left as they are
	 * @param list<Link> $itemLinks The Links of the To-Do's Checklist Items
	 * @throws HabiticaException
	 * @throws \RuntimeException The task could not be read back for updating
	 */
	public function merge(HabiticaClient $habitica, Credentials $credentials, Link $link, NextcloudTask $task, array $todo, SyncResult $result, ?Subtasks $subtasks = null, array $itemLinks = []): void {
		if ($task->cancelled || $task->isSubtask()) {
			return;
		}
		$uid = $link->getUserId();
		$tz = $this->preferences->timezone($uid);
		$todoFields = TaskMapper::todoFields($todo, $tz, $link->getAppReminder(), $this->tagBooks[$uid] ?? null);
		if ($subtasks === null) {
			$task = $task->withFields($task->fields->withOutline($todoFields->outline));
		}

		$plan = MergePlanner::plan(
			$link->baselineHashes(),
			$task->fields,
			$task->lastModified,
			$todoFields,
			TaskMapper::todoModified($todo),
		);

		$task = $this->applyToNextcloud($task, $plan, $tz, $this->preferences->difficultyMap($uid), $result);
		if ($plan->merged->completed && in_array(TaskFields::COMPLETED, $plan->nextcloud, true)) {
			$this->activity->record($uid, Activity::COMPLETED_FROM_HABITICA, $plan->merged->title);
		}
		$appReminder = $this->appReminder($uid, $task, $plan->merged);
		$this->applyToHabitica($habitica, $credentials, $link, $todo, $plan, $tz, $appReminder, $result);

		$hashes = $plan->merged->hashes();
		if ($hashes !== $link->baselineHashes() || $appReminder !== $link->getAppReminder()) {
			$link->setBaselineHashes($hashes);
			$link->setAppReminder($appReminder);
			$link->setSyncedAt($this->timeFactory->getTime());
			$this->links->update($link);
		}

		if ($subtasks !== null) {
			$this->checklist->sync($habitica, $credentials, $link, $subtasks->children($task->uid), $itemLinks, $todo, $result);
		}
	}

	/**
	 * Bring the checklist of a pair linked during this pass in step with the task's Subtasks.
	 *
	 * @param list<NextcloudTask> $subtasks The task's first-level Subtasks
	 * @param array<array-key, mixed> $todo
	 * @throws HabiticaException
	 */
	public function syncChecklist(HabiticaClient $habitica, Credentials $credentials, Link $link, array $subtasks, array $todo, SyncResult $result): void {
		$this->checklist->sync($habitica, $credentials, $link, $subtasks, [], $todo, $result);
	}

	/**
	 * One side of a linked pair is gone (ADR 0004). Deleting an open item deletes its counterpart;
	 * when a completed one disappears — Habitica clears old completed To-Dos, people tidy finished
	 * tasks away — only the Link goes, and the other side keeps its history.
	 *
	 * @param array<array-key, mixed>|null $todo
	 * @throws HabiticaException
	 */
	public function delete(HabiticaClient $habitica, Credentials $credentials, Link $link, ?NextcloudTask $task, ?array $todo, SyncResult $result): void {
		$baseline = $link->baselineHashes();
		$wasCompleted = ($baseline[TaskFields::COMPLETED] ?? null) === (new TaskFields('', '', true))->hashes()[TaskFields::COMPLETED];

		if ($task === null && $todo !== null && !$wasCompleted && !TaskMapper::todoFields($todo)->completed) {
			$habitica->deleteTodo($credentials, $link->getHabiticaId());
			$result->deletedInHabitica++;
			$this->activity->record($link->getUserId(), Activity::REMOVED_FROM_HABITICA, TaskMapper::todoFields($todo)->title);
		} elseif ($todo === null && $task !== null && !$wasCompleted && !$task->fields->completed) {
			$this->taskLists->trashTask($task->calendarId, $task->objectUri);
			$result->deletedInNextcloud++;
			$this->activity->record($link->getUserId(), Activity::TRASHED, $task->fields->title);
		}

		$this->links->deleteForParent($link->getUserId(), $link->getHabiticaId());
		$this->links->delete($link);
		$result->unlinked++;
	}

	/**
	 * The reminder the app adds at a task's due time, when the user wants one and the task is due at
	 * a time of day without reminders of its own (ADR 0007).
	 */
	private function appReminder(string $uid, NextcloudTask $task, TaskFields $fields): ?string {
		if ($task->dueTime === null || $fields->reminders !== [] || $fields->completed) {
			return null;
		}
		return $this->preferences->dueTimeReminder($uid) ? $task->dueTime : null;
	}

	/**
	 * @param array<array-key, mixed> $todo
	 * @throws HabiticaException
	 */
	private function applyToHabitica(HabiticaClient $habitica, Credentials $credentials, Link $link, array $todo, MergePlan $plan, \DateTimeZone $tz, ?string $appReminder, SyncResult $result): void {
		$fields = $plan->habitica;
		if ($appReminder !== $link->getAppReminder() && !in_array(TaskFields::REMINDERS, $fields, true)) {
			$fields[] = TaskFields::REMINDERS;
		}
		if ($fields === []) {
			return;
		}

		$todoId = $link->getHabiticaId();
		$update = TaskMapper::todoUpdate($plan->merged, $fields, $tz, $todo, $appReminder, $this->tagBooks[$link->getUserId()] ?? null);
		if ($update !== []) {
			$habitica->updateTodo($credentials, $todoId, $update);
		}
		if (in_array(TaskFields::COMPLETED, $fields, true)) {
			$uid = $link->getUserId();
			$before = $plan->merged->completed ? $this->stats($uid, $habitica, $credentials) : null;
			$after = $habitica->scoreTodo($credentials, $todoId, $plan->merged->completed);
			$this->stats[$uid] = $after;
			$this->characters->forget($uid);
			if ($plan->merged->completed) {
				$result->completedInHabitica++;
				$this->recordCompletion($uid, $plan->merged->title, $before, $after);
			}
		}
		$result->updatedInHabitica++;
	}

	/**
	 * Tick a Daily off in Habitica and record what it earned.
	 *
	 * @throws HabiticaException
	 */
	public function scoreDaily(HabiticaClient $habitica, Credentials $credentials, string $uid, string $dailyId, string $title): void {
		$before = $this->stats($uid, $habitica, $credentials);
		$after = $habitica->scoreDaily($credentials, $dailyId);
		$this->stats[$uid] = $after;
		$this->characters->forget($uid);
		$this->recordCompletion($uid, $title, $before, $after);
	}

	/**
	 * @return array<array-key, mixed>|null
	 */
	private function stats(string $uid, HabiticaClient $habitica, Credentials $credentials): ?array {
		if (!array_key_exists($uid, $this->stats)) {
			try {
				$this->stats[$uid] = $habitica->getStats($credentials);
			} catch (HabiticaException) {
				$this->stats[$uid] = null;
			}
		}
		return $this->stats[$uid];
	}

	/**
	 * What completing a To-Do earned, from the stats before and after scoring it. Experience starts
	 * over at a new level, so a level-up is reported instead of an experience gain.
	 *
	 * @param array<array-key, mixed>|null $before
	 * @param array<array-key, mixed> $after
	 */
	private function recordCompletion(string $uid, string $title, ?array $before, array $after): void {
		$number = static fn (?array $stats, string $key): ?float => $stats !== null ? Json::numberAt($stats, $key) : null;
		$levelBefore = $number($before, 'lvl');
		$levelAfter = $number($after, 'lvl');
		$levelUp = $levelBefore !== null && $levelAfter !== null && $levelAfter > $levelBefore;
		$expBefore = $number($before, 'exp');
		$expAfter = $number($after, 'exp');
		$gpBefore = $number($before, 'gp');
		$gpAfter = $number($after, 'gp');

		$this->activity->record(
			$uid,
			Activity::COMPLETED,
			$title,
			!$levelUp && $expBefore !== null && $expAfter !== null ? round($expAfter - $expBefore, 1) : null,
			$gpBefore !== null && $gpAfter !== null ? round($gpAfter - $gpBefore, 1) : null,
			$levelUp,
		);
	}

	/**
	 * @return NextcloudTask The task as it is afterwards
	 */
	private function applyToNextcloud(NextcloudTask $task, MergePlan $plan, \DateTimeZone $tz, DifficultyMap $difficulty, SyncResult $result): NextcloudTask {
		if ($plan->nextcloud === []) {
			return $task;
		}
		$data = $this->taskLists->taskData($task->calendarId, $task->objectUri);
		$updated = $data !== null ? TaskMapper::applyToVTodo($data, $plan->merged, $plan->nextcloud, $this->now(), $tz, $difficulty) : null;
		if ($updated === null) {
			throw new \RuntimeException('The task could not be read');
		}
		$this->taskLists->updateTask($task->calendarId, $task->objectUri, $updated);
		$result->updatedInNextcloud++;
		return TaskMapper::fromVTodo($task->calendarId, $task->objectUri, $updated, $task->lastModified, $tz, $difficulty) ?? $task;
	}

	public function now(): \DateTimeImmutable {
		return \DateTimeImmutable::createFromFormat('U', (string)$this->timeFactory->getTime()) ?: new \DateTimeImmutable();
	}
}
