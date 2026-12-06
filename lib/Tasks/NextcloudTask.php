<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Tasks;

use OCA\Habitica\Sync\RepeatRule;
use OCA\Habitica\Sync\TaskFields;

/**
 * A VTODO as read from a task list.
 */
final readonly class NextcloudTask {
	public function __construct(
		public int $calendarId,
		public string $objectUri,
		public string $uid,
		public TaskFields $fields,
		public bool $completed,
		public bool $cancelled,
		public ?string $parentUid,
		public int $lastModified,
		public ?string $dueTime = null,
		/** Whether the task repeats (has a repeat rule): the Nextcloud side of a Daily */
		public bool $recurring = false,
		/** How the task repeats, when it has a rule that can be read */
		public ?RepeatRule $repeat = null,
	) {
	}

	public function isOpen(): bool {
		return !$this->completed && !$this->cancelled;
	}

	public function withFields(TaskFields $fields): self {
		return new self($this->calendarId, $this->objectUri, $this->uid, $fields, $this->completed, $this->cancelled, $this->parentUid, $this->lastModified, $this->dueTime, $this->recurring, $this->repeat);
	}

	public function isSubtask(): bool {
		return $this->parentUid !== null;
	}
}
