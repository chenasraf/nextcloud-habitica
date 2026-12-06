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
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ISecureRandom;

/**
 * Keeps a linked task's first-level Subtasks and its To-Do's Checklist Items in step, each pair on
 * its own Link (ADR 0006). Only the title and whether it is done sync; a Checklist Item has nothing
 * else.
 */
class ChecklistSync {
	private const FIELDS = [TaskFields::TITLE, TaskFields::COMPLETED];

	public function __construct(
		private LinkMapper $links,
		private TaskListStore $taskLists,
		private ITimeFactory $timeFactory,
		private ISecureRandom $random,
	) {
	}

	/**
	 * @param Link $parent The Link of the task and To-Do the items belong to
	 * @param list<NextcloudTask> $subtasks The task's first-level Subtasks
	 * @param list<Link> $itemLinks The Links of the To-Do's Checklist Items
	 * @param array<array-key, mixed> $todo The To-Do or Daily
	 * @param bool $completion Whether ticks sync; a Daily done for the day keeps that day's ticks
	 *                         while its task already shows the next occurrence
	 * @throws HabiticaException
	 */
	public function sync(HabiticaClient $habitica, Credentials $credentials, Link $parent, array $subtasks, array $itemLinks, array $todo, SyncResult $result, bool $completion = true): void {
		$todoId = $parent->getHabiticaId();
		$todoModified = TaskMapper::todoModified($todo);
		$items = self::items($todo);
		$byUri = [];
		foreach ($subtasks as $subtask) {
			$byUri[$subtask->objectUri] = $subtask;
		}

		foreach ($itemLinks as $link) {
			$subtask = $byUri[$link->getObjectUri()] ?? null;
			$item = $items[$link->getHabiticaId()] ?? null;
			unset($byUri[$link->getObjectUri()], $items[$link->getHabiticaId()]);
			if ($subtask !== null && $link->getCalendarId() === $subtask->calendarId && $item !== null) {
				$this->merge($habitica, $credentials, $todoId, $link, $subtask, $item, $todoModified, $result, $completion);
			} else {
				$this->delete($habitica, $credentials, $todoId, $link, $subtask, $item, $result);
			}
		}

		// Pair what is left by title before creating anything, so items that already exist on both
		// sides, e.g. after a First Sync, aren't doubled.
		foreach ($byUri as $uri => $subtask) {
			foreach ($items as $id => $item) {
				if ($item->title === $subtask->fields->title) {
					$this->link($parent, $subtask, (string)$id, new TaskFields($item->title, completed: $subtask->fields->completed));
					unset($byUri[$uri], $items[$id]);
					break;
				}
			}
		}

		foreach ($byUri as $subtask) {
			if ($subtask->fields->title === '') {
				continue;
			}
			$known = array_keys(self::items($todo));
			$todo = $habitica->addChecklistItem($credentials, $todoId, $subtask->fields->title);
			$itemId = null;
			foreach (array_keys(self::items($todo)) as $id) {
				if (!in_array($id, $known, true)) {
					$itemId = (string)$id;
				}
			}
			if ($itemId === null) {
				throw new HabiticaException('Habitica did not return the new Checklist Item', 0);
			}
			if ($subtask->fields->completed && $completion) {
				$habitica->toggleChecklistItem($credentials, $todoId, $itemId);
			}
			$this->link($parent, $subtask, $itemId, self::fields($subtask->fields));
			$result->updatedInHabitica++;
		}

		foreach ($items as $id => $item) {
			if ($item->title === '') {
				continue;
			}
			$uid = $this->random->generate(32, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
			$subtask = new NextcloudTask($parent->getCalendarId(), $uid . '.ics', $uid, $item, $item->completed, false, $parent->getTaskUid(), 0);
			$this->taskLists->createTask($subtask->calendarId, $subtask->objectUri, TaskMapper::newVTodo($item, $uid, $this->now(), parentUid: $parent->getTaskUid()));
			$this->link($parent, $subtask, (string)$id, $item);
			$result->updatedInNextcloud++;
		}
	}

	/**
	 * @throws HabiticaException
	 */
	private function merge(HabiticaClient $habitica, Credentials $credentials, string $todoId, Link $link, NextcloudTask $subtask, TaskFields $item, int $todoModified, SyncResult $result, bool $completion): void {
		$plan = MergePlanner::plan($link->baselineHashes(), self::fields($subtask->fields), $subtask->lastModified, $item, $todoModified, $completion ? self::FIELDS : [TaskFields::TITLE]);

		if ($plan->nextcloud !== []) {
			$data = $this->taskLists->taskData($subtask->calendarId, $subtask->objectUri);
			$updated = $data !== null ? TaskMapper::applyToVTodo($data, $plan->merged, $plan->nextcloud, $this->now()) : null;
			if ($updated === null) {
				throw new \RuntimeException('The Subtask could not be read');
			}
			$this->taskLists->updateTask($subtask->calendarId, $subtask->objectUri, $updated);
			$result->updatedInNextcloud++;
		}
		if ($plan->habitica !== []) {
			if (in_array(TaskFields::TITLE, $plan->habitica, true)) {
				$habitica->renameChecklistItem($credentials, $todoId, $link->getHabiticaId(), $plan->merged->title);
			}
			if (in_array(TaskFields::COMPLETED, $plan->habitica, true)) {
				$habitica->toggleChecklistItem($credentials, $todoId, $link->getHabiticaId());
			}
			$result->updatedInHabitica++;
		}

		$hashes = self::baseline($plan->merged);
		if (!$completion) {
			$hashes[TaskFields::COMPLETED] = $link->baselineHashes()[TaskFields::COMPLETED] ?? $hashes[TaskFields::COMPLETED];
		}
		if ($hashes !== $link->baselineHashes()) {
			$link->setBaselineHashes($hashes);
			$link->setSyncedAt($this->timeFactory->getTime());
			$this->links->update($link);
		}
	}

	/**
	 * The same deletion rules as for To-Dos (ADR 0004): removing an open item removes its
	 * counterpart, and a done one disappearing only drops the Link.
	 *
	 * @throws HabiticaException
	 */
	private function delete(HabiticaClient $habitica, Credentials $credentials, string $todoId, Link $link, ?NextcloudTask $subtask, ?TaskFields $item, SyncResult $result): void {
		$wasCompleted = ($link->baselineHashes()[TaskFields::COMPLETED] ?? null) === (new TaskFields('', completed: true))->hashes()[TaskFields::COMPLETED];
		if ($subtask === null && $item !== null && !$wasCompleted && !$item->completed) {
			$habitica->deleteChecklistItem($credentials, $todoId, $link->getHabiticaId());
			$result->updatedInHabitica++;
		} elseif ($item === null && $subtask !== null && !$wasCompleted && !$subtask->fields->completed) {
			$this->taskLists->trashTask($subtask->calendarId, $subtask->objectUri);
			$result->updatedInNextcloud++;
		}
		$this->links->delete($link);
	}

	private function link(Link $parent, NextcloudTask $subtask, string $itemId, TaskFields $fields): void {
		$now = $this->timeFactory->getTime();
		$link = new Link();
		$link->setUserId($parent->getUserId());
		$link->setCalendarId($subtask->calendarId);
		$link->setObjectUri($subtask->objectUri);
		$link->setTaskUid($subtask->uid);
		$link->setHabiticaId($itemId);
		$link->setHabiticaType(Link::TYPE_CHECKLIST_ITEM);
		$link->setParentId($parent->getHabiticaId());
		$link->setBaselineHashes(self::baseline($fields));
		$link->setSyncedAt($now);
		$link->setCreatedAt($now);
		$this->links->insert($link);
	}

	/**
	 * A Subtask's fields narrowed to what a Checklist Item can hold.
	 */
	private static function fields(TaskFields $fields): TaskFields {
		return new TaskFields($fields->title, completed: $fields->completed);
	}

	/**
	 * @return array<string, string>
	 */
	private static function baseline(TaskFields $fields): array {
		return array_intersect_key($fields->hashes(), array_flip(self::FIELDS));
	}

	/**
	 * @param array<array-key, mixed> $todo
	 * @return array<string, TaskFields> by item ID
	 */
	private static function items(array $todo): array {
		$items = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($todo['checklist'] ?? null) as $entry) {
			$entry = Json::asArray($entry);
			$id = Json::stringAt($entry, 'id');
			if ($id !== null) {
				$items[$id] = new TaskFields(Json::stringAt($entry, 'text') ?? '', completed: ($entry['completed'] ?? false) === true);
			}
		}
		return $items;
	}

	private function now(): \DateTimeImmutable {
		return \DateTimeImmutable::createFromFormat('U', (string)$this->timeFactory->getTime()) ?: new \DateTimeImmutable();
	}
}
