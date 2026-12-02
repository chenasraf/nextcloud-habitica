<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * The outcome of merging one linked task and To-Do.
 */
final readonly class MergePlan {
	/**
	 * @param TaskFields $merged What both sides hold once the plan is applied
	 * @param list<string> $nextcloud Fields to write to the task
	 * @param list<string> $habitica Fields to write to the To-Do
	 */
	public function __construct(
		public TaskFields $merged,
		public array $nextcloud,
		public array $habitica,
	) {
	}

	public function isEmpty(): bool {
		return $this->nextcloud === [] && $this->habitica === [];
	}
}
