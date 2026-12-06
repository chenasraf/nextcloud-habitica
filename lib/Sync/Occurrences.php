<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VTodo;
use Sabre\VObject\ParseException;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\RRuleIterator;

/**
 * Reads and moves the current occurrence of a Recurring Task.
 *
 * A completion moves the Task forward, the way Nextcloud Tasks and tasks.org complete a repeating
 * task themselves: its start and due shift to the next occurrence and it stays open. Clients that
 * record completed occurrences some other way all display this form correctly.
 */
final class Occurrences {
	/** Daily occurrences for well over fifty years */
	private const MAX_STEPS = 20000;

	/**
	 * The day the Task's current occurrence is due, in $tz.
	 */
	public static function currentDay(string $ics, \DateTimeZone $tz): ?string {
		$todo = self::parse($ics)[1] ?? null;
		$current = $todo !== null ? self::current($todo) : null;
		return $current !== null ? self::day($current, $tz) : null;
	}

	/**
	 * What a client's ticks leave in the Task, whichever way the client records them: the current
	 * occurrence (moved forward by Nextcloud Tasks, tasks.org and OpenTasks), the latest occurrence
	 * completed on its own (jtx Board, Thunderbird) and whether the whole series is completed.
	 *
	 * @return array{current: string|null, override: string|null, done: bool}
	 */
	public static function read(string $ics, \DateTimeZone $tz): array {
		[$calendar, $todo] = self::parse($ics) ?? [null, null];
		if ($calendar === null || $todo === null) {
			return ['current' => null, 'override' => null, 'done' => false];
		}
		$override = null;
		/** @psalm-suppress MixedAssignment sabre types select() as a plain array */
		foreach ($calendar->select('VTODO') as $component) {
			$recurrenceId = $component instanceof VTodo ? self::property($component, 'RECURRENCE-ID') : null;
			if ($component instanceof VTodo && $recurrenceId !== null && self::isCompleted($component)) {
				$day = self::day($recurrenceId, $tz);
				$override = $override === null || $day > $override ? $day : $override;
			}
		}
		$current = self::current($todo);
		return [
			'current' => $current !== null ? self::day($current, $tz) : null,
			'override' => $override,
			'done' => self::isCompleted($todo),
		];
	}

	/**
	 * The latest occurrence a client ticked off between two readings of the Task.
	 *
	 * @param array{current: string|null, override: string|null, done: bool}|null $before Null when the Task was never read
	 * @param array{current: string|null, override: string|null, done: bool} $now The reading of $ics
	 * @return string|null The occurrence's day, or null when nothing was ticked off
	 */
	public static function tickedOn(?array $before, array $now, string $ics, \DateTimeZone $tz): ?string {
		if ($before === null) {
			return null;
		}
		$days = [];
		if ($before['current'] !== null && $now['current'] !== null && $now['current'] > $before['current']) {
			// Moved forward: the last occurrence it moved past is the one ticked.
			$days[] = self::lastBefore($ics, $before['current'], $now['current'], $tz) ?? $before['current'];
		}
		if ($now['override'] !== null && ($before['override'] === null || $now['override'] > $before['override'])) {
			$days[] = $now['override'];
		}
		if ($now['done'] && !$before['done'] && $now['current'] !== null) {
			$days[] = $now['current'];
		}
		return $days !== [] ? max($days) : null;
	}

	/**
	 * Move the Task to its first occurrence due after $after, open again.
	 *
	 * @param string $after A day as "YYYY-MM-DD"
	 * @return array{ics: string, from: string, to: string}|null Null when the Task doesn't repeat or
	 *                                                           its series has no occurrence after that day
	 */
	public static function moveForward(string $ics, string $after, \DateTimeZone $tz, \DateTimeInterface $now): ?array {
		[$calendar, $todo] = self::parse($ics) ?? [null, null];
		if ($calendar === null || $todo === null || !isset($todo->RRULE)) {
			return null;
		}
		$current = self::current($todo);
		if ($current === null) {
			return null;
		}

		$from = self::day($current, $tz);
		$to = null;
		$passed = 0;
		foreach (self::days($todo, null, $tz) as $day) {
			if ($day > $after) {
				$to = $day;
				break;
			}
			if ($day >= $from) {
				$passed++;
			}
		}
		if ($to === null) {
			return null;
		}

		self::shift($todo, self::daysBetween($from, $to), $tz);
		// The rule now counts from the new start, so occurrences moved past are no longer left to come.
		self::addToCount($todo, -$passed);
		self::reopen($todo, $now);
		return ['ics' => $calendar->serialize(), 'from' => $from, 'to' => $to];
	}

	/**
	 * Whether the Task's series has ended: completed as a whole, or past the end its rule sets.
	 * A series that ends after a number of times ends by being completed, since the app and the
	 * clients that move a Task forward count down what is left.
	 */
	public static function ended(string $ics, \DateTimeZone $tz): bool {
		$todo = self::parse($ics)[1] ?? null;
		if ($todo === null || !isset($todo->RRULE)) {
			return false;
		}
		if (self::isCompleted($todo)) {
			return true;
		}
		$current = self::current($todo);
		$until = self::ruleParts($todo)['UNTIL'] ?? null;
		if ($current === null || $until === null) {
			return false;
		}
		$end = match (true) {
			str_ends_with($until, 'Z') => \DateTimeImmutable::createFromFormat('Ymd\\THis\\Z', $until, new \DateTimeZone('UTC')),
			str_contains($until, 'T') => \DateTimeImmutable::createFromFormat('Ymd\\THis', $until, $tz),
			default => \DateTimeImmutable::createFromFormat('!Ymd', $until, $tz),
		};
		return $end !== false && $end->setTimezone($tz)->format('Y-m-d') < self::day($current, $tz);
	}

	/**
	 * Whether the Task's rule ends, after a number of times or on a date.
	 */
	public static function hasEnd(string $ics): bool {
		$todo = self::parse($ics)[1] ?? null;
		$parts = $todo !== null ? self::ruleParts($todo) : [];
		return isset($parts['COUNT']) || isset($parts['UNTIL']);
	}

	/**
	 * Complete the whole series, e.g. once its last occurrence is done.
	 */
	public static function complete(string $ics, \DateTimeInterface $now): ?string {
		[$calendar, $todo] = self::parse($ics) ?? [null, null];
		if ($calendar === null || $todo === null) {
			return null;
		}
		foreach (['STATUS' => 'COMPLETED', 'COMPLETED' => $now, 'PERCENT-COMPLETE' => 100, 'LAST-MODIFIED' => $now, 'DTSTAMP' => $now] as $name => $value) {
			$todo->remove($name);
			$todo->add($name, $value);
		}
		return $calendar->serialize();
	}

	/**
	 * Move the Task's current occurrence to $day, open, e.g. back to where a completion moved it from.
	 *
	 * @param string $day A day as "YYYY-MM-DD"
	 * @return string|null The updated object, or null when it has no current occurrence
	 */
	public static function moveTo(string $ics, string $day, \DateTimeZone $tz, \DateTimeInterface $now): ?string {
		[$calendar, $todo] = self::parse($ics) ?? [null, null];
		$current = $todo !== null ? self::current($todo) : null;
		if ($calendar === null || $todo === null || $current === null) {
			return null;
		}
		$from = self::day($current, $tz);
		$back = 0;
		if ($day < $from) {
			foreach (self::days($todo, $day, $tz) as $occurrence) {
				if ($occurrence >= $from) {
					break;
				}
				$back++;
			}
		}
		self::shift($todo, self::daysBetween($from, $day), $tz);
		self::addToCount($todo, $back);
		self::reopen($todo, $now);
		return $calendar->serialize();
	}

	/**
	 * Give the Task a new repeat rule, its current occurrence moved to $day, which must be a day
	 * the rule picks since the rule counts from there.
	 *
	 * @param string $day A day as "YYYY-MM-DD"
	 * @return string|null The updated object, or null when it has no current occurrence
	 */
	public static function reschedule(string $ics, string $rule, string $day, \DateTimeZone $tz, \DateTimeInterface $now): ?string {
		[$calendar, $todo] = self::parse($ics) ?? [null, null];
		$current = $todo !== null ? self::current($todo) : null;
		if ($calendar === null || $todo === null || $current === null) {
			return null;
		}
		self::shift($todo, self::daysBetween(self::day($current, $tz), $day), $tz);
		$todo->remove('RRULE');
		$todo->add('RRULE', $rule);
		foreach (['LAST-MODIFIED', 'DTSTAMP'] as $name) {
			$todo->remove($name);
			$todo->add($name, $now);
		}
		return $calendar->serialize();
	}

	/**
	 * The Task's last occurrence due before $day, counting from the one due on $from.
	 */
	private static function lastBefore(string $ics, string $from, string $day, \DateTimeZone $tz): ?string {
		$todo = self::parse($ics)[1] ?? null;
		if ($todo === null || !isset($todo->RRULE)) {
			return null;
		}
		$last = null;
		foreach (self::days($todo, $from, $tz) as $occurrence) {
			if ($occurrence >= $day) {
				break;
			}
			$last = $occurrence;
		}
		return $last;
	}

	/**
	 * The days the Task's occurrences are due, in order, from its start or from the one due on $from.
	 *
	 * @return \Generator<int, string>
	 */
	private static function days(VTodo $todo, ?string $from, \DateTimeZone $tz): \Generator {
		$base = self::property($todo, 'DTSTART') ?? self::property($todo, 'DUE');
		$current = self::current($todo);
		if ($base === null || $current === null || !isset($todo->RRULE)) {
			return;
		}
		// A due later than the start stays that far after each occurrence's start.
		$gap = self::daysBetween(self::day($base, $tz), self::day($current, $tz));
		$start = \DateTimeImmutable::createFromInterface($base->getDateTime($tz));
		if ($from !== null) {
			// Clients that move a Task forward move its start too, so earlier occurrences are gone from the rule.
			$start = $start->modify(sprintf('%+d days', self::daysBetween(self::day($current, $tz), $from)));
		}
		try {
			$occurrences = new RRuleIterator((string)$todo->RRULE, $start);
		} catch (\Throwable) {
			return;
		}
		for ($steps = 0; $occurrences->valid() && $steps < self::MAX_STEPS; $steps++, $occurrences->next()) {
			/** @var mixed $occurrence sabre leaves current() untyped */
			$occurrence = $occurrences->current();
			if (!$occurrence instanceof \DateTimeInterface) {
				return;
			}
			yield self::shiftDay(\DateTimeImmutable::createFromInterface($occurrence)->setTimezone($tz)->format('Y-m-d'), $gap);
		}
	}

	/**
	 * @return array<string, string> The repeat rule's parts by name
	 */
	private static function ruleParts(VTodo $todo): array {
		$parts = [];
		$rule = isset($todo->RRULE) ? (string)$todo->RRULE : '';
		foreach (explode(';', strtoupper($rule)) as $part) {
			[$key, $value] = array_pad(explode('=', $part, 2), 2, '');
			if ($key !== '') {
				$parts[$key] = $value;
			}
		}
		return $parts;
	}

	private static function addToCount(VTodo $todo, int $by): void {
		$parts = self::ruleParts($todo);
		if ($by === 0 || !isset($parts['COUNT'])) {
			return;
		}
		$parts['COUNT'] = (string)max(1, (int)$parts['COUNT'] + $by);
		$todo->remove('RRULE');
		$todo->add('RRULE', implode(';', array_map(fn (string $key, string $value): string => $key . '=' . $value, array_keys($parts), $parts)));
	}

	private static function isCompleted(VTodo $todo): bool {
		$status = isset($todo->STATUS) ? strtoupper((string)$todo->STATUS) : '';
		$percent = isset($todo->{'PERCENT-COMPLETE'}) ? (int)(string)$todo->{'PERCENT-COMPLETE'} : 0;
		return $status === 'COMPLETED' || isset($todo->COMPLETED) || $percent >= 100;
	}

	private static function current(VTodo $todo): ?DateTimeProperty {
		return self::property($todo, 'DUE') ?? self::property($todo, 'DTSTART');
	}

	/**
	 * Shift the start and due by whole days, keeping their time of day and how each is written.
	 */
	private static function shift(VTodo $todo, int $days, \DateTimeZone $tz): void {
		if ($days === 0) {
			return;
		}
		foreach (['DTSTART', 'DUE'] as $name) {
			$property = self::property($todo, $name);
			if ($property === null) {
				continue;
			}
			$floating = $property->isFloating() === true;
			$moment = \DateTimeImmutable::createFromInterface($property->getDateTime($floating || !$property->hasTime() ? $tz : null));
			$property->setDateTime($moment->modify(sprintf('%+d days', $days)), $floating);
		}
	}

	private static function reopen(VTodo $todo, \DateTimeInterface $now): void {
		$todo->remove('STATUS');
		$todo->add('STATUS', 'NEEDS-ACTION');
		$todo->remove('COMPLETED');
		$todo->remove('PERCENT-COMPLETE');
		foreach (['LAST-MODIFIED', 'DTSTAMP'] as $name) {
			$todo->remove($name);
			$todo->add($name, $now);
		}
	}

	private static function day(DateTimeProperty $property, \DateTimeZone $tz): string {
		return \DateTimeImmutable::createFromInterface($property->getDateTime($tz))->setTimezone($tz)->format('Y-m-d');
	}

	private static function daysBetween(string $from, string $to): int {
		$utc = new \DateTimeZone('UTC');
		$a = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $utc);
		$b = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $utc);
		return $a !== false && $b !== false ? intdiv($b->getTimestamp() - $a->getTimestamp(), 86400) : 0;
	}

	private static function shiftDay(string $day, int $days): string {
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
		return $date !== false ? $date->modify(sprintf('%+d days', $days))->format('Y-m-d') : $day;
	}

	private static function property(VTodo $todo, string $name): ?DateTimeProperty {
		/** @psalm-suppress MixedAssignment sabre types select() as a plain array */
		foreach ($todo->select($name) as $property) {
			if ($property instanceof DateTimeProperty) {
				return $property;
			}
		}
		return null;
	}

	/**
	 * @return array{VCalendar, VTodo}|null
	 */
	private static function parse(string $ics): ?array {
		try {
			$calendar = Reader::read($ics);
		} catch (ParseException) {
			return null;
		}
		if (!$calendar instanceof VCalendar) {
			return null;
		}
		$todo = $calendar->getBaseComponent('VTODO');
		return $todo instanceof VTodo ? [$calendar, $todo] : null;
	}
}
