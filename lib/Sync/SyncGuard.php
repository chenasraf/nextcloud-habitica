<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * Which users this request is syncing right now, so the calendar events fired by the sync's own
 * writes aren't mistaken for the user changing a task.
 */
final class SyncGuard {
	/** @var array<string, int> */
	private static array $active = [];

	public static function enter(string $uid): void {
		self::$active[$uid] = (self::$active[$uid] ?? 0) + 1;
	}

	public static function leave(string $uid): void {
		if ((self::$active[$uid] ?? 0) <= 1) {
			unset(self::$active[$uid]);
		} else {
			self::$active[$uid]--;
		}
	}

	public static function isSyncing(string $uid): bool {
		return isset(self::$active[$uid]);
	}
}
