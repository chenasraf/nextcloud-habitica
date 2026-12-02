<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Util\Json;

/**
 * Plans the First Sync of Synced Lists that have never synced: open tasks and open To-Dos with
 * the same title are linked instead of duplicated, and everything else is created on the other
 * side. Completed items on either side are left out.
 */
final class FirstSyncPlanner {
	/**
	 * @param list<SyncedList> $lists Every Synced List; those without a first sync are planned
	 * @param list<NextcloudTask> $tasks Unlinked tasks in the pending lists
	 * @param array<array-key, array<array-key, mixed>> $todos Unlinked open To-Dos by Habitica ID
	 */
	public static function plan(array $lists, array $tasks, array $todos): FirstSyncPlan {
		$pending = [];
		foreach ($lists as $list) {
			if ($list->getFirstSyncedAt() === null) {
				$pending[$list->getCalendarId()] = $list;
			}
		}
		if ($pending === []) {
			return new FirstSyncPlan([], [], []);
		}

		$tasks = array_values(array_filter(
			$tasks,
			fn (NextcloudTask $task): bool => isset($pending[$task->calendarId])
				&& $task->isOpen() && !$task->isSubtask() && $task->fields->title !== '',
		));
		usort($tasks, fn (NextcloudTask $a, NextcloudTask $b): int => [$a->lastModified, $a->objectUri] <=> [$b->lastModified, $b->objectUri]);

		/** @var list<array{id: string, todo: array<array-key, mixed>, list: SyncedList, created: string}> $inScope */
		$inScope = [];
		foreach ($todos as $id => $todo) {
			$alias = Json::stringAt($todo, 'alias');
			if (Json::stringAt($todo, 'text') === null || ($alias !== null && TaskMapper::isOwnAlias($alias))) {
				continue;
			}
			$target = self::targetList($lists, $todo);
			if ($target === null || !isset($pending[$target->getCalendarId()])) {
				continue;
			}
			$inScope[] = ['id' => (string)$id, 'todo' => $todo, 'list' => $target, 'created' => Json::stringAt($todo, 'createdAt') ?? ''];
		}
		usort($inScope, fn (array $a, array $b): int => [$a['created'], $a['id']] <=> [$b['created'], $b['id']]);

		$matches = [];
		$toHabitica = [];
		foreach ($tasks as $task) {
			$match = null;
			foreach ($inScope as $i => $candidate) {
				if (Json::stringAt($candidate['todo'], 'text') === $task->fields->title) {
					$match = $i;
					break;
				}
			}
			if ($match === null) {
				$toHabitica[] = $task;
				continue;
			}
			$matches[] = ['task' => $task, 'todoId' => $inScope[$match]['id']];
			unset($inScope[$match]);
		}

		$toNextcloud = [];
		foreach ($inScope as $candidate) {
			$toNextcloud[] = ['todo' => $candidate['todo'], 'list' => $candidate['list']];
		}

		return new FirstSyncPlan($matches, $toHabitica, $toNextcloud);
	}

	/**
	 * The Synced List a To-Do belongs in: the first whose List Tag it carries, else the Default List.
	 *
	 * @param list<SyncedList> $lists
	 * @param array<array-key, mixed> $todo
	 */
	public static function targetList(array $lists, array $todo): ?SyncedList {
		$tags = array_filter(Json::asArray($todo['tags'] ?? null), 'is_string');
		foreach ($lists as $list) {
			if ($list->getListTagId() !== null && in_array($list->getListTagId(), $tags, true)) {
				return $list;
			}
		}
		foreach ($lists as $list) {
			if ($list->isDefault()) {
				return $list;
			}
		}
		return null;
	}
}
