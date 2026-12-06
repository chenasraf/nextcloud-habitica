<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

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
	 */
	public function __construct(
		public readonly array $matches,
		public readonly array $toNextcloud,
		public readonly array $neverDue,
		public readonly array $toHabitica = [],
	) {
	}
}
