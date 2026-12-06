<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * How a Recurring Task repeats: its repeat rule and the day the rule counts from.
 */
final readonly class RepeatRule {
	/**
	 * @param string $rule The RRULE value
	 * @param string $start The day ("YYYY-MM-DD") the series starts, which the rule counts from
	 * @param bool $offset Whether the task falls due on a different day than it starts
	 */
	public function __construct(
		public string $rule,
		public string $start,
		public bool $offset = false,
	) {
	}
}
