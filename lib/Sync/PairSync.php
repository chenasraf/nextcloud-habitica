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
		private ITimeFactory $timeFactory,
	) {
	}

	public function link(string $uid, int $calendarId, string $objectUri, string $taskUid, string $habiticaId, TaskFields $fields): Link {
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

		$plan = MergePlanner::plan(
			$link->baselineHashes(),
			$task->fields,
			$task->lastModified,
			TaskMapper::todoFields($todo),
			TaskMapper::todoModified($todo),
		);

		$this->applyToHabitica($habitica, $credentials, $link->getHabiticaId(), $plan, $result);
		$this->applyToNextcloud($task, $plan, $result);

		$hashes = $plan->merged->hashes();
		if ($hashes !== $link->baselineHashes()) {
			$link->setBaselineHashes($hashes);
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
	 * @throws HabiticaException
	 */
	private function applyToHabitica(HabiticaClient $habitica, Credentials $credentials, string $todoId, MergePlan $plan, SyncResult $result): void {
		if ($plan->habitica === []) {
			return;
		}
		$update = TaskMapper::todoUpdate($plan->merged, $plan->habitica);
		if ($update !== []) {
			$habitica->updateTodo($credentials, $todoId, $update);
		}
		if (in_array(TaskFields::COMPLETED, $plan->habitica, true)) {
			$habitica->scoreTodo($credentials, $todoId, $plan->merged->completed);
			if ($plan->merged->completed) {
				$result->completedInHabitica++;
			}
		}
		$result->updatedInHabitica++;
	}

	private function applyToNextcloud(NextcloudTask $task, MergePlan $plan, SyncResult $result): void {
		if ($plan->nextcloud === []) {
			return;
		}
		$data = $this->taskLists->taskData($task->calendarId, $task->objectUri);
		$updated = $data !== null ? TaskMapper::applyToVTodo($data, $plan->merged, $plan->nextcloud, $this->now()) : null;
		if ($updated === null) {
			throw new \RuntimeException('The task could not be read');
		}
		$this->taskLists->updateTask($task->calendarId, $task->objectUri, $updated);
		$result->updatedInNextcloud++;
	}

	public function now(): \DateTimeImmutable {
		return \DateTimeImmutable::createFromFormat('U', (string)$this->timeFactory->getTime()) ?: new \DateTimeImmutable();
	}
}
