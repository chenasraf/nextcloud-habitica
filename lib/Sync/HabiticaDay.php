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

	/**
	 * The Habitica Day the user's Dailies are being ticked for. Habitica only starts a new day when
	 * its reset runs, which happens when the user next opens a Habitica app, so until then ticks
	 * still count for the day of the last reset.
	 *
	 * @param int|null $lastReset When Habitica's reset last ran (its lastCron), if known
	 * @return string The day as "YYYY-MM-DD"
	 */
	public static function current(int $now, ?int $lastReset, int $timezoneOffset, int $dayStart): string {
		return self::at(min($now, $lastReset ?? $now), $timezoneOffset, $dayStart);
	}

	public static function next(string $day): string {
		return self::shift($day, '+1 day');
	}

	public static function previous(string $day): string {
		return self::shift($day, '-1 day');
	}

	private static function shift(string $day, string $by): string {
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
		return $date !== false ? $date->modify($by)->format('Y-m-d') : $day;
	}
}
