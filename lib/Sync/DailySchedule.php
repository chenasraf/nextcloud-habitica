<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Util\Json;

/**
 * When a Daily is due, the way Habitica decides it (shouldDo in website/common/script/cron.js),
 * and the iCalendar repeat rule that gives the same days.
 *
 * Habitica's own "nextDue" list is a display estimate that ignores some settings (monthly dates,
 * for one), so the days here follow the rule Habitica applies at its daily reset instead.
 */
final readonly class DailySchedule {
	private const WEEKDAYS = ['su' => 'SU', 'm' => 'MO', 't' => 'TU', 'w' => 'WE', 'th' => 'TH', 'f' => 'FR', 's' => 'SA'];
	/** ISO-8601 weekday number (1 = Monday) of each Habitica repeat key. */
	private const WEEKDAY_NUMBERS = ['m' => 1, 't' => 2, 'w' => 3, 'th' => 4, 'f' => 5, 's' => 6, 'su' => 7];
	/** How far ahead to look for the next due day; a Daily further out than this is treated as never due. */
	private const SEARCH_DAYS = 3 * 366;

	/**
	 * @param 'daily'|'weekly'|'monthly'|'yearly' $frequency
	 * @param list<string> $weekdays Habitica repeat keys, in Monday-first order
	 * @param list<int> $daysOfMonth
	 * @param list<int> $weeksOfMonth 0 for the first week
	 */
	private function __construct(
		public string $frequency,
		public int $everyX,
		public \DateTimeImmutable $start,
		public array $weekdays,
		public array $daysOfMonth,
		public array $weeksOfMonth,
	) {
	}

	/**
	 * @param array<array-key, mixed> $daily
	 * @param int $timezoneOffset Habitica's preferences.timezoneOffset: minutes behind UTC, as JavaScript counts them
	 * @return self|null Null when the Daily is never due (no start date, or a repeat with no days picked)
	 */
	public static function fromDaily(array $daily, int $timezoneOffset): ?self {
		$frequency = Json::stringAt($daily, 'frequency');
		$everyX = Json::intAt($daily, 'everyX') ?? 1;
		$startDate = Json::stringAt($daily, 'startDate');
		$startTime = $startDate !== null ? strtotime($startDate) : false;
		if (!in_array($frequency, ['daily', 'weekly', 'monthly', 'yearly'], true) || $everyX < 1 || $everyX > 9999 || $startTime === false) {
			return null;
		}
		// Habitica reads the start date in the user's time zone and ignores its time of day.
		$start = (new \DateTimeImmutable('@' . ($startTime - $timezoneOffset * 60)))->setTime(0, 0);

		$repeat = Json::asArray($daily['repeat'] ?? null);
		$weekdays = array_values(array_filter(array_keys(self::WEEKDAY_NUMBERS), fn (string $key): bool => ($repeat[$key] ?? false) === true));
		$daysOfMonth = self::ints($daily['daysOfMonth'] ?? null, 1, 31);
		$weeksOfMonth = self::ints($daily['weeksOfMonth'] ?? null, 0, 4);

		$neverDue = match ($frequency) {
			'weekly' => $weekdays === [],
			'monthly' => $weeksOfMonth !== [] ? $weekdays === [] : $daysOfMonth === [],
			default => false,
		};
		return $neverDue ? null : new self($frequency, $everyX, $start, $weekdays, $daysOfMonth, $weeksOfMonth);
	}

	/**
	 * Whether the Daily is due on this day ("YYYY-MM-DD").
	 */
	public function isDueOn(string $day): bool {
		$date = self::date($day);
		if ($date === null || $date < $this->start) {
			return false;
		}
		$daysSinceStart = intdiv($date->getTimestamp() - $this->start->getTimestamp(), 86400);
		$monthsSinceStart = ((int)$date->format('Y') - (int)$this->start->format('Y')) * 12 + (int)$date->format('n') - (int)$this->start->format('n');

		return match ($this->frequency) {
			'daily' => $daysSinceStart % $this->everyX === 0,
			// Habitica counts weeks in seven-day steps from the start date, not by calendar week.
			'weekly' => $this->onWeekday($date) && intdiv($daysSinceStart, 7) % $this->everyX === 0,
			'monthly' => $monthsSinceStart % $this->everyX === 0 && ($this->weeksOfMonth !== []
				? $this->onWeekday($date) && in_array(intdiv((int)$date->format('j') - 1, 7), $this->weeksOfMonth, true)
				: in_array((int)$date->format('j'), $this->daysOfMonth, true)),
			'yearly' => $date->format('m-d') === $this->start->format('m-d')
				&& ((int)$date->format('Y') - (int)$this->start->format('Y')) % $this->everyX === 0,
		};
	}

	/**
	 * The first day the Daily is due on or after $day, or null when it isn't due within three years.
	 */
	public function dueOnOrAfter(string $day): ?string {
		$date = self::date($day);
		if ($date === null) {
			return null;
		}
		if ($date < $this->start) {
			$date = $this->start;
		}
		for ($i = 0; $i < self::SEARCH_DAYS; $i++) {
			$candidate = $date->modify('+' . $i . ' days')->format('Y-m-d');
			if ($this->isDueOn($candidate)) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * The iCalendar repeat rule (RRULE value) for a series whose first occurrence is a day the
	 * Daily is due. Anchored there, it gives exactly the Daily's due days.
	 */
	public function repeatRule(): string {
		$parts = ['FREQ=' . strtoupper($this->frequency), 'INTERVAL=' . $this->everyX];
		$days = array_map(fn (string $key): string => self::WEEKDAYS[$key], $this->weekdays);
		switch ($this->frequency) {
			case 'weekly':
				$parts[] = 'BYDAY=' . implode(',', $days);
				// Week steps start on the start date's weekday, so a calendar week must too.
				$parts[] = 'WKST=' . self::WEEKDAYS[array_search((int)$this->start->format('N'), self::WEEKDAY_NUMBERS, true) ?: 'm'];
				break;
			case 'monthly':
				if ($this->weeksOfMonth !== []) {
					$byDay = [];
					foreach ($this->weeksOfMonth as $week) {
						foreach ($days as $code) {
							$byDay[] = ($week + 1) . $code;
						}
					}
					$parts[] = 'BYDAY=' . implode(',', $byDay);
				} else {
					$parts[] = 'BYMONTHDAY=' . implode(',', $this->daysOfMonth);
				}
				break;
		}
		return implode(';', $parts);
	}

	private function onWeekday(\DateTimeImmutable $date): bool {
		$key = array_search((int)$date->format('N'), self::WEEKDAY_NUMBERS, true);
		return $key !== false && in_array($key, $this->weekdays, true);
	}

	private static function date(string $day): ?\DateTimeImmutable {
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
		return $date !== false && $date->format('Y-m-d') === $day ? $date : null;
	}

	/**
	 * @return list<int>
	 */
	private static function ints(mixed $values, int $min, int $max): array {
		$ints = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($values) as $value) {
			if (is_int($value) && $value >= $min && $value <= $max) {
				$ints[] = $value;
			}
		}
		$ints = array_values(array_unique($ints));
		sort($ints);
		return $ints;
	}
}
