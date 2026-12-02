<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Tasks\NextcloudTask;

/**
 * What the First Sync of the user's pending Synced Lists would do.
 */
final class FirstSyncPlan {
	/**
	 * @param list<array{task: NextcloudTask, todoId: string}> $matches Pairs that will be linked
	 * @param list<NextcloudTask> $toHabitica Tasks that will get a new To-Do
	 * @param list<array{todo: array<array-key, mixed>, list: SyncedList}> $toNextcloud To-Dos that will get a new task, and the list it lands in
	 */
	public function __construct(
		public readonly array $matches,
		public readonly array $toHabitica,
		public readonly array $toNextcloud,
	) {
	}
}
