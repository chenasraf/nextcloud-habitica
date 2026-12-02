<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Tasks\TaskListStore;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * What sync does to one task and its To-Do: link them, merge them, or apply a deletion. Shared by
 * the full sync and the push of a single changed task.
 */
class PairSync {
	public function __construct(
		private LinkMapper $links,
		private TaskListStore $taskLists,
		private UserPreferences $preferences,
		private ITimeFactory $timeFactory,
	) {
	}

	public function link(string $uid, int $calendarId, string $objectUri, string $taskUid, string $habiticaId, TaskFields $fields, ?string $appReminder = null): Link {
		$now = $this->timeFactory->getTime();
		$link = new Link();
		$link->setUserId($uid);
		$link->setCalendarId($calendarId);
		$link->setObjectUri($objectUri);
		$link->setTaskUid($taskUid);
		$link->setHabiticaId($habiticaId);
		$link->setHabiticaType(Link::TYPE_TODO);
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
			'todo' => TaskMapper::newTodo($task, $listTagId, $this->preferences->timezone($uid), $appReminder),
			'appReminder' => $appReminder,
		];
	}

	/**
	 * @param array<array-key, mixed> $todo
	 */
	public function todoFields(string $uid, array $todo, ?Link $link = null): TaskFields {
		return TaskMapper::todoFields($todo, $this->preferences->timezone($uid), $link?->getAppReminder());
	}

	/**
	 * Bring one linked pair in step, field by field (ADR 0003). Completing a task scores its To-Do;
	 * completing a To-Do completes its task.
	 *
	 * @param array<array-key, mixed> $todo
	 * @throws HabiticaException
	 * @throws \RuntimeException The task could not be read back for updating
	 */
	public function merge(HabiticaClient $habitica, Credentials $credentials, Link $link, NextcloudTask $task, array $todo, SyncResult $result): void {
		if ($task->cancelled || $task->isSubtask()) {
			return;
		}
		$uid = $link->getUserId();
		$tz = $this->preferences->timezone($uid);

		$plan = MergePlanner::plan(
			$link->baselineHashes(),
			$task->fields,
			$task->lastModified,
			TaskMapper::todoFields($todo, $tz, $link->getAppReminder()),
			TaskMapper::todoModified($todo),
		);

		$task = $this->applyToNextcloud($task, $plan, $tz, $this->preferences->difficultyMap($uid), $result);
		$appReminder = $this->appReminder($uid, $task, $plan->merged);
		$this->applyToHabitica($habitica, $credentials, $link, $todo, $plan, $tz, $appReminder, $result);

		$hashes = $plan->merged->hashes();
		if ($hashes !== $link->baselineHashes() || $appReminder !== $link->getAppReminder()) {
			$link->setBaselineHashes($hashes);
			$link->setAppReminder($appReminder);
			$link->setSyncedAt($this->timeFactory->getTime());
			$this->links->update($link);
		}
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
		} elseif ($todo === null && $task !== null && !$wasCompleted && !$task->fields->completed) {
			$this->taskLists->trashTask($task->calendarId, $task->objectUri);
			$result->deletedInNextcloud++;
		}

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
		$update = TaskMapper::todoUpdate($plan->merged, $fields, $tz, $todo, $appReminder);
		if ($update !== []) {
			$habitica->updateTodo($credentials, $todoId, $update);
		}
		if (in_array(TaskFields::COMPLETED, $fields, true)) {
			$habitica->scoreTodo($credentials, $todoId, $plan->merged->completed);
			if ($plan->merged->completed) {
				$result->completedInHabitica++;
			}
		}
		$result->updatedInHabitica++;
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
