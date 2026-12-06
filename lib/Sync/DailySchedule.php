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
	 * The Schedule nearest to a Recurring Task's repeat rule. Habitica can't express every rule
	 * (the last Friday of a month, only some months, several times a day, a series that ends); such
	 * a rule gets the nearest Schedule, flagged approximate.
	 *
	 * @return array{schedule: self, approximate: bool}|null Null when the rule can't be read
	 */
	public static function fromRule(RepeatRule $repeat): ?array {
		$start = self::date($repeat->start);
		$parts = [];
		foreach (explode(';', strtoupper(trim($repeat->rule))) as $part) {
			[$key, $value] = array_pad(explode('=', $part, 2), 2, '');
			if ($key !== '') {
				$parts[$key] = $value;
			}
		}
		$frequency = $parts['FREQ'] ?? '';
		if ($start === null || $frequency === '') {
			return null;
		}
		$approximate = $repeat->offset;
		// Habitica has no end to a series and no way to narrow one down to some months, weeks or days of the year.
		foreach (['COUNT', 'UNTIL', 'BYMONTH', 'BYYEARDAY', 'BYWEEKNO', 'BYSETPOS'] as $key) {
			$approximate = $approximate || isset($parts[$key]);
		}
		$interval = (int)($parts['INTERVAL'] ?? '1');
		$everyX = max(1, min(9999, $interval));
		$approximate = $approximate || $everyX !== $interval;

		/** @var list<array{int|null, string}> $byDay Ordinal and Habitica weekday key */
		$byDay = [];
		$weekdayKeys = array_flip(self::WEEKDAYS);
		foreach (array_filter(explode(',', $parts['BYDAY'] ?? '')) as $day) {
			if (preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $day, $match) !== 1) {
				$approximate = true;
				continue;
			}
			$byDay[] = [$match[1] !== '' ? (int)$match[1] : null, $weekdayKeys[$match[2]]];
		}
		$byMonthDay = array_map('intval', array_filter(explode(',', $parts['BYMONTHDAY'] ?? '')));
		$startKey = self::weekdayKey($start);
		$startDay = (int)$start->format('j');

		switch ($frequency) {
			case 'DAILY':
				if ($byDay !== []) {
					// Some clients write "every weekday" as a daily rule narrowed to those days.
					$approximate = $approximate || $everyX !== 1 || self::hasOrdinal($byDay) || $byMonthDay !== [];
					return ['schedule' => new self('weekly', 1, self::weekStart($start, $parts['WKST'] ?? 'MO'), self::weekdays($byDay), [], []), 'approximate' => $approximate];
				}
				return ['schedule' => new self('daily', $everyX, $start, [], [], []), 'approximate' => $approximate || $byMonthDay !== []];
			case 'WEEKLY':
				$approximate = $approximate || self::hasOrdinal($byDay) || $byMonthDay !== [];
				$weekdays = $byDay !== [] ? self::weekdays($byDay) : [$startKey];
				// Habitica counts weeks in seven-day steps from its start, so start on the rule's first day of the week.
				return ['schedule' => new self('weekly', $everyX, self::weekStart($start, $parts['WKST'] ?? 'MO'), $weekdays, [], []), 'approximate' => $approximate];
			case 'MONTHLY':
				if ($byDay !== []) {
					$approximate = $approximate || $byMonthDay !== [];
					$weeks = [];
					foreach ($byDay as [$ordinal]) {
						if ($ordinal === null) {
							array_push($weeks, 0, 1, 2, 3, 4);
						} elseif ($ordinal >= 1 && $ordinal <= 5) {
							$weeks[] = $ordinal - 1;
						} else {
							// Counted from the end of the month: the last becomes the fourth, the one before it the third.
							$approximate = true;
							$weeks[] = max(0, min(3, 4 + $ordinal));
						}
					}
					$weeks = array_values(array_unique($weeks));
					sort($weeks);
					$weekdays = self::weekdays($byDay);
					// Habitica pairs every picked week with every picked day.
					$approximate = $approximate || count($byDay) !== count($weeks) * count($weekdays) && !self::everyWeek($byDay);
					return ['schedule' => new self('monthly', $everyX, $start, $weekdays, [], $weeks), 'approximate' => $approximate];
				}
				$days = [];
				foreach ($byMonthDay as $day) {
					if ($day >= 1 && $day <= 31) {
						$days[] = $day;
					} elseif ($day <= -1 && $day >= -31) {
						$approximate = true;
						$days[] = 32 + $day;
					}
				}
				if ($days === []) {
					$approximate = $approximate || $byMonthDay !== [];
					$days = [$startDay];
				}
				$days = array_values(array_unique($days));
				sort($days);
				return ['schedule' => new self('monthly', $everyX, $start, [], $days, []), 'approximate' => $approximate];
			case 'YEARLY':
				$approximate = $approximate || $byDay !== [] || $byMonthDay !== [];
				return ['schedule' => new self('yearly', $everyX, $start, [], [], []), 'approximate' => $approximate];
			default:
				// More often than once a day: Habitica expects it every day.
				return ['schedule' => new self('daily', 1, $start, [], [], []), 'approximate' => true];
		}
	}

	/**
	 * The Schedule as the fields of a Habitica Daily.
	 *
	 * @param int $timezoneOffset Habitica's preferences.timezoneOffset
	 * @return array<string, mixed>
	 */
	public function toDaily(int $timezoneOffset): array {
		$repeat = [];
		foreach (array_keys(self::WEEKDAY_NUMBERS) as $key) {
			$repeat[$key] = in_array($key, $this->weekdays, true);
		}
		return [
			'frequency' => $this->frequency,
			'everyX' => $this->everyX,
			// Midnight in the user's time zone, which is how Habitica reads it back.
			'startDate' => gmdate('Y-m-d\TH:i:s.000\Z', $this->start->getTimestamp() + $timezoneOffset * 60),
			'repeat' => $repeat,
			'daysOfMonth' => $this->daysOfMonth,
			'weeksOfMonth' => $this->weeksOfMonth,
		];
	}

	/**
	 * Tells Schedules apart by the days they are due. Start dates that only move a series along by
	 * whole repeats, as completing a Recurring Task does, give the same fingerprint.
	 */
	public function fingerprint(): string {
		$days = intdiv($this->start->getTimestamp(), 86400);
		$months = (int)$this->start->format('Y') * 12 + (int)$this->start->format('n') - 1;
		$phase = match ($this->frequency) {
			'daily' => $days % $this->everyX,
			'weekly' => $this->everyX > 1 ? $days % (7 * $this->everyX) : 0,
			'monthly' => $months % $this->everyX,
			'yearly' => $this->start->format('m-d') . '/' . ((int)$this->start->format('Y') % $this->everyX),
		};
		// Only the settings the frequency reads; Habitica keeps the others as they were last set.
		$byWeek = $this->frequency === 'monthly' && $this->weeksOfMonth !== [];
		return implode('|', [
			$this->frequency,
			$this->everyX,
			$phase,
			$this->frequency === 'weekly' || $byWeek ? implode(',', $this->weekdays) : '',
			$this->frequency === 'monthly' && !$byWeek ? implode(',', $this->daysOfMonth) : '',
			$byWeek ? implode(',', $this->weeksOfMonth) : '',
		]);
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

	/**
	 * @param list<array{int|null, string}> $byDay
	 * @return list<string> Habitica repeat keys, in Monday-first order
	 */
	private static function weekdays(array $byDay): array {
		$keys = array_column($byDay, 1);
		return array_values(array_filter(array_keys(self::WEEKDAY_NUMBERS), fn (string $key): bool => in_array($key, $keys, true)));
	}

	/**
	 * @param list<array{int|null, string}> $byDay
	 */
	private static function hasOrdinal(array $byDay): bool {
		return array_filter($byDay, fn (array $day): bool => $day[0] !== null) !== [];
	}

	/**
	 * @param list<array{int|null, string}> $byDay
	 */
	private static function everyWeek(array $byDay): bool {
		return !self::hasOrdinal($byDay);
	}

	private static function weekdayKey(\DateTimeImmutable $date): string {
		return array_search((int)$date->format('N'), self::WEEKDAY_NUMBERS, true) ?: 'm';
	}

	/**
	 * The last day on or before $date that begins a week, by the rule's WKST.
	 */
	private static function weekStart(\DateTimeImmutable $date, string $weekStart): \DateTimeImmutable {
		$key = array_flip(self::WEEKDAYS)[$weekStart] ?? 'm';
		$back = ((int)$date->format('N') - self::WEEKDAY_NUMBERS[$key] + 7) % 7;
		return $date->modify('-' . $back . ' days');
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
