<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Util\Json;

/**
 * What a Daily's history says Habitica's reset did with it.
 *
 * Every reset that finds a Daily unticked adds an entry marked not completed, whether or not it
 * counts a miss: a sleeping user, a Stealth buff or a day the Daily was not due all leave one. Only
 * a counted miss scores the Daily down, so its value drops from the entry before.
 */
final class DailyHistory {
	/**
	 * Whether the first reset after $day counted the Daily as missed.
	 *
	 * @param array<array-key, mixed> $daily
	 * @param string $day A Habitica Day as "YYYY-MM-DD"
	 */
	public static function missedAfter(array $daily, string $day, int $timezoneOffset, int $dayStart): bool {
		$previous = null;
		foreach (self::entries($daily) as $entry) {
			if ($entry['completed'] === false && HabiticaDay::at(intdiv($entry['date'], 1000), $timezoneOffset, $dayStart) > $day) {
				return $previous !== null ? $entry['value'] < $previous : $entry['isDue'];
			}
			$previous = $entry['value'];
		}
		return false;
	}

	/**
	 * @param array<array-key, mixed> $daily
	 * @return list<array{date: int, value: float, completed: bool, isDue: bool}> Oldest first
	 */
	private static function entries(array $daily): array {
		$entries = [];
		/** @psalm-suppress MixedAssignment checked per entry */
		foreach (Json::asArray($daily['history'] ?? null) as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$date = Json::numberAt($entry, 'date');
			$value = Json::numberAt($entry, 'value');
			if ($date === null || $value === null) {
				continue;
			}
			$entries[] = [
				'date' => (int)$date,
				'value' => $value,
				'completed' => ($entry['completed'] ?? null) === true,
				'isDue' => ($entry['isDue'] ?? null) === true,
			];
		}
		usort($entries, fn (array $a, array $b): int => $a['date'] <=> $b['date']);
		return $entries;
	}
}
