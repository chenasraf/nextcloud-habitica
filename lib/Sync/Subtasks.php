<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Tasks\NextcloudTask;

/**
 * The parent and child relations among the tasks of one task list.
 */
final class Subtasks {
	/** @var array<string, list<NextcloudTask>> Children by parent UID */
	private array $children = [];

	/**
	 * @param list<NextcloudTask> $tasks Every task of one task list
	 */
	public function __construct(array $tasks) {
		foreach ($tasks as $task) {
			if ($task->parentUid !== null && $task->parentUid !== $task->uid && !$task->cancelled) {
				$this->children[$task->parentUid][] = $task;
			}
		}
	}

	/**
	 * The task's first-level Subtasks, which sync as its To-Do's Checklist Items.
	 *
	 * @return list<NextcloudTask>
	 */
	public function children(string $uid): array {
		return $this->children[$uid] ?? [];
	}

	/**
	 * The Subtasks below the first level, each under the first-level Subtask it belongs to.
	 */
	public function outline(string $uid): string {
		$lines = [];
		foreach ($this->children($uid) as $child) {
			$below = [];
			$this->collect($child->uid, 1, $below, [$uid => true, $child->uid => true]);
			if ($below !== []) {
				$lines[] = Outline::line(0, $child->fields->completed, $child->fields->title);
				array_push($lines, ...$below);
			}
		}
		return implode("\n", $lines);
	}

	/**
	 * Every task in the list, with the outline of its deeper Subtasks among its fields.
	 *
	 * @param list<NextcloudTask> $tasks
	 * @return list<NextcloudTask>
	 */
	public static function withOutlines(array $tasks): array {
		$tree = new self($tasks);
		return array_map(
			fn (NextcloudTask $task): NextcloudTask => $task->isSubtask() ? $task : $task->withFields($task->fields->withOutline($tree->outline($task->uid))),
			$tasks,
		);
	}

	/**
	 * @param list<string> $lines
	 * @param array<string, true> $seen Guards against RELATED-TO loops
	 */
	private function collect(string $uid, int $depth, array &$lines, array $seen): void {
		foreach ($this->children($uid) as $child) {
			if (isset($seen[$child->uid])) {
				continue;
			}
			$lines[] = Outline::line($depth, $child->fields->completed, $child->fields->title);
			$this->collect($child->uid, $depth + 1, $lines, $seen + [$child->uid => true]);
		}
	}
}
