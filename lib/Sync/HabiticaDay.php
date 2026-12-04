<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * Which day Habitica counts as the user's current one: their local date, shifted back by their
 * day start hour, so 01:00 with a 04:00 day start still belongs to the previous day.
 */
final class HabiticaDay {
	/**
	 * @param int $timezoneOffset Habitica's preferences.timezoneOffset: minutes behind UTC, as JavaScript counts them
	 * @param int $dayStart Habitica's preferences.dayStart, the hour (0-23) a new day begins
	 * @return string The day as "YYYY-MM-DD"
	 */
	public static function at(int $time, int $timezoneOffset, int $dayStart): string {
		$dayStart = max(0, min(23, $dayStart));
		return gmdate('Y-m-d', $time - $timezoneOffset * 60 - $dayStart * 3600);
	}

	public static function next(string $day): string {
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
		return $date !== false ? $date->modify('+1 day')->format('Y-m-d') : $day;
	}
}
