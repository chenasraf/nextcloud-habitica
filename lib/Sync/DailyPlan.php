<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Tasks\NextcloudTask;

/**
 * What syncing the user's unlinked Dailies would do.
 */
final class DailyPlan {
	/**
	 * @param list<array{task: NextcloudTask, dailyId: string}> $matches Recurring Tasks that will be linked to a same-titled Daily
	 * @param list<array{daily: array<array-key, mixed>, schedule: DailySchedule, list: SyncedList}> $toNextcloud Dailies that will get a new Recurring Task, and the list it lands in
	 * @param list<array<array-key, mixed>> $neverDue Dailies set to be due on no days, which get no task
	 * @param list<array{task: NextcloudTask, schedule: DailySchedule, approximate: bool}> $toHabitica Recurring Tasks that will get a new Daily
	 * @param list<array{link: Link, task: NextcloudTask, schedule: DailySchedule, approximate: bool}> $toDaily Tasks that gained a repeat rule, whose To-Do will be replaced by a Daily
	 * @param list<array{link: Link, task: NextcloudTask}> $toTodo Tasks that lost their repeat rule, whose Daily will be replaced by a To-Do
	 */
	public function __construct(
		public readonly array $matches,
		public readonly array $toNextcloud,
		public readonly array $neverDue,
		public readonly array $toHabitica = [],
		public readonly array $toDaily = [],
		public readonly array $toTodo = [],
	) {
	}
}
