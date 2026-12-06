<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * Merges one linked task and To-Do field by field against their Baseline: a field changed on one
 * side takes that side's value, and a field changed on both sides (a Conflict) takes the most
 * recent edit.
 */
final class MergePlanner {
	/**
	 * @param array<string, string> $baseline Field fingerprints as of the last sync
	 * @param int $nextcloudModified When the task was last edited, as a Unix timestamp
	 * @param int $habiticaModified When the To-Do was last edited, as a Unix timestamp
	 * @param list<string> $fields Which of {@see TaskFields}' fields the pair shares
	 */
	public static function plan(
		array $baseline,
		TaskFields $nextcloud,
		int $nextcloudModified,
		TaskFields $habitica,
		int $habiticaModified,
		array $fields = TaskFields::ALL,
	): MergePlan {
		$nextcloudHashes = $nextcloud->hashes();
		$habiticaHashes = $habitica->hashes();

		$merged = $nextcloud;
		$toNextcloud = [];
		$toHabitica = [];
		foreach ($fields as $field) {
			if ($nextcloudHashes[$field] === $habiticaHashes[$field]) {
				continue;
			}
			// A Baseline from before difficulty synced can't say who changed it. Habitica held a
			// difficulty all along while the task's priority was never sent, so Habitica's stands.
			$base = $baseline[$field] ?? ($field === TaskFields::DIFFICULTY ? $nextcloudHashes[$field] : TaskFields::defaultHash($field));
			$nextcloudChanged = $nextcloudHashes[$field] !== $base;
			$habiticaChanged = $habiticaHashes[$field] !== $base;

			$habiticaWins = match (true) {
				// The outline mirrors Subtasks that only exist in Nextcloud.
				$field === TaskFields::OUTLINE => false,
				$habiticaChanged && !$nextcloudChanged => true,
				$nextcloudChanged && !$habiticaChanged => false,
				// Both changed, or the Baseline matches neither side: the most recent edit wins,
				// and Nextcloud wins a tie since the task is where people keep their lists.
				default => $habiticaModified > $nextcloudModified,
			};

			if ($habiticaWins) {
				$merged = $merged->with($field, $habitica);
				$toNextcloud[] = $field;
			} else {
				$toHabitica[] = $field;
			}
		}

		return new MergePlan($merged, $toNextcloud, $toHabitica);
	}
}
