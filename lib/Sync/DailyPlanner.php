<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Util\Json;

/**
 * Plans what happens to Dailies that have no Link yet: an open Recurring Task with the same title
 * is linked instead of duplicated, and every other Daily gets a Recurring Task in the Synced List
 * its List Tag names, or in the Default List.
 */
final class DailyPlanner {
	/**
	 * @param list<SyncedList> $lists Every Synced List; only those whose First Sync is done take part
	 * @param list<NextcloudTask> $tasks Unlinked tasks in the Synced Lists
	 * @param array<array-key, array<array-key, mixed>> $dailies Unlinked Dailies by Habitica ID
	 * @param int $timezoneOffset Habitica's preferences.timezoneOffset
	 */
	public static function plan(array $lists, array $tasks, array $dailies, int $timezoneOffset): DailyPlan {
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
		foreach ($dailies as $id => $daily) {
			$alias = Json::stringAt($daily, 'alias');
			if (Json::stringAt($daily, 'text') === null || ($alias !== null && TaskMapper::isOwnAlias($alias))) {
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
		foreach ($tasks as $task) {
			foreach ($inScope as $i => $candidate) {
				if (Json::stringAt($candidate['daily'], 'text') === $task->fields->title) {
					$matches[] = ['task' => $task, 'dailyId' => $candidate['id']];
					unset($inScope[$i]);
					break;
				}
			}
		}

		$toNextcloud = [];
		foreach ($inScope as $candidate) {
			$schedule = DailySchedule::fromDaily($candidate['daily'], $timezoneOffset);
			if ($schedule !== null) {
				$toNextcloud[] = ['daily' => $candidate['daily'], 'schedule' => $schedule, 'list' => $candidate['list']];
			}
		}

		return new DailyPlan($matches, $toNextcloud, $neverDue);
	}
}
