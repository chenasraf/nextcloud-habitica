<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Util\Json;

/**
 * Plans what happens to Dailies and Recurring Tasks that have no Link yet: an open Recurring Task
 * with the same title as a Daily is linked to it instead of duplicated, every other Daily gets a
 * Recurring Task in the Synced List its List Tag names, or in the Default List, and every other
 * Recurring Task gets a Daily. A linked task that gained or lost its repeat rule has its counterpart
 * replaced, since Habitica can't change a task's type.
 */
final class DailyPlanner {
	/**
	 * @param list<SyncedList> $lists Every Synced List; only those whose First Sync is done take part
	 * @param list<NextcloudTask> $tasks Unlinked tasks in the Synced Lists
	 * @param array<array-key, array<array-key, mixed>> $dailies Unlinked Dailies by Habitica ID
	 * @param int $timezoneOffset Habitica's preferences.timezoneOffset
	 * @param array{toDaily: list<array{link: Link, task: NextcloudTask, schedule: DailySchedule, approximate: bool}>, toTodo: list<array{link: Link, task: NextcloudTask}>} $replacements From {@see replacements()}
	 */
	public static function plan(array $lists, array $tasks, array $dailies, int $timezoneOffset, array $replacements = ['toDaily' => [], 'toTodo' => []]): DailyPlan {
		$active = [];
		foreach ($lists as $list) {
			if ($list->getFirstSyncedAt() !== null) {
				$active[$list->getCalendarId()] = true;
			}
		}

		$tasks = array_values(array_filter(
			$tasks,
			fn (NextcloudTask $task): bool => isset($active[$task->calendarId]) && $task->recurring
				&& $task->isOpen() && !$task->isSubtask() && $task->fields->title !== '',
		));
		usort($tasks, fn (NextcloudTask $a, NextcloudTask $b): int => [$a->lastModified, $a->objectUri] <=> [$b->lastModified, $b->objectUri]);

		/** @var list<array{id: string, daily: array<array-key, mixed>, list: SyncedList}> $inScope */
		$inScope = [];
		$neverDue = [];
		$byAlias = [];
		foreach ($dailies as $id => $daily) {
			$alias = Json::stringAt($daily, 'alias');
			if ($alias !== null && TaskMapper::isOwnAlias($alias)) {
				// The app made it for a task; it goes back to that task, never to a new one.
				$byAlias[$alias] = (string)$id;
				continue;
			}
			if (Json::stringAt($daily, 'text') === null) {
				continue;
			}
			// A Daily belonging in a list whose First Sync isn't confirmed waits for it.
			$target = FirstSyncPlanner::targetList($lists, $daily);
			if ($target === null || !isset($active[$target->getCalendarId()])) {
				continue;
			}
			if (DailySchedule::fromDaily($daily, $timezoneOffset) === null) {
				$neverDue[] = $daily;
				continue;
			}
			$inScope[] = ['id' => (string)$id, 'daily' => $daily, 'list' => $target];
		}
		usort($inScope, fn (array $a, array $b): int => [Json::stringAt($a['daily'], 'createdAt') ?? '', $a['id']] <=> [Json::stringAt($b['daily'], 'createdAt') ?? '', $b['id']]);

		$matches = [];
		$toHabitica = [];
		foreach ($tasks as $task) {
			$own = $byAlias[TaskMapper::alias($task->uid)] ?? null;
			if ($own !== null) {
				$matches[] = ['task' => $task, 'dailyId' => $own];
				continue;
			}
			foreach ($inScope as $i => $candidate) {
				if (Json::stringAt($candidate['daily'], 'text') === $task->fields->title) {
					$matches[] = ['task' => $task, 'dailyId' => $candidate['id']];
					unset($inScope[$i]);
					continue 2;
				}
			}
			$converted = $task->repeat !== null ? DailySchedule::fromRule($task->repeat) : null;
			if ($converted !== null) {
				$toHabitica[] = ['task' => $task, 'schedule' => $converted['schedule'], 'approximate' => $converted['approximate']];
			}
		}

		$toNextcloud = [];
		foreach ($inScope as $candidate) {
			$schedule = DailySchedule::fromDaily($candidate['daily'], $timezoneOffset);
			if ($schedule !== null) {
				$toNextcloud[] = ['daily' => $candidate['daily'], 'schedule' => $schedule, 'list' => $candidate['list']];
			}
		}

		return new DailyPlan($matches, $toNextcloud, $neverDue, $toHabitica, $replacements['toDaily'], $replacements['toTodo']);
	}

	/**
	 * Linked tasks whose repeat rule no longer matches their counterpart: a task that gained one
	 * replaces its open To-Do with a Daily, and one that lost it replaces its Daily with a To-Do.
	 * A completed To-Do keeps its history and is never replaced.
	 *
	 * @param list<Link> $todoLinks To-Do Links
	 * @param array<array-key, Link> $dailyLinks Daily Links
	 * @param list<NextcloudTask> $tasks Every task in the active Synced Lists
	 * @param array<array-key, mixed>|null $openTodos Open To-Dos by Habitica ID; null when not known, as for a preview, taking every To-Do for open
	 * @return array{toDaily: list<array{link: Link, task: NextcloudTask, schedule: DailySchedule, approximate: bool}>, toTodo: list<array{link: Link, task: NextcloudTask}>}
	 */
	public static function replacements(array $todoLinks, array $dailyLinks, array $tasks, ?array $openTodos): array {
		$byKey = [];
		foreach ($tasks as $task) {
			if ($task->isOpen() && !$task->isSubtask() && $task->fields->title !== '') {
				$byKey[$task->calendarId . '/' . $task->objectUri] = $task;
			}
		}

		$toDaily = [];
		foreach ($todoLinks as $link) {
			$task = $byKey[$link->getCalendarId() . '/' . $link->getObjectUri()] ?? null;
			$converted = $task?->repeat !== null ? DailySchedule::fromRule($task->repeat) : null;
			if ($task !== null && $converted !== null && ($openTodos === null || isset($openTodos[$link->getHabiticaId()]))) {
				$toDaily[] = ['link' => $link, 'task' => $task, 'schedule' => $converted['schedule'], 'approximate' => $converted['approximate']];
			}
		}

		$toTodo = [];
		foreach ($dailyLinks as $link) {
			$task = $byKey[$link->getCalendarId() . '/' . $link->getObjectUri()] ?? null;
			if ($task !== null && !$task->recurring) {
				$toTodo[] = ['link' => $link, 'task' => $task];
			}
		}

		return ['toDaily' => $toDaily, 'toTodo' => $toTodo];
	}
}
