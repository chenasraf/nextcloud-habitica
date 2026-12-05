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
	 * Whether a client ticked an occurrence off between two readings of the Task.
	 *
	 * @param array{current: string|null, override: string|null, done: bool}|null $before Null when the Task was never read
	 * @param array{current: string|null, override: string|null, done: bool} $now
	 */
	public static function ticked(?array $before, array $now): bool {
		if ($before === null) {
			return false;
		}
		return ($before['current'] !== null && $now['current'] !== null && $now['current'] > $before['current'])
			|| ($now['override'] !== null && ($before['override'] === null || $now['override'] > $before['override']))
			|| ($now['done'] && !$before['done']);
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
		$base = self::property($todo, 'DTSTART') ?? self::property($todo, 'DUE');
		$current = self::current($todo);
		if ($base === null || $current === null) {
			return null;
		}

		$baseDay = self::day($base, $tz);
		$from = self::day($current, $tz);
		// A due later than the start stays that far after each occurrence's start.
		$gap = self::daysBetween($baseDay, $from);

		try {
			$occurrences = new RRuleIterator((string)$todo->RRULE, $base->getDateTime($tz));
		} catch (\Throwable) {
			return null;
		}
		$to = null;
		for ($steps = 0; $occurrences->valid() && $steps < self::MAX_STEPS; $steps++, $occurrences->next()) {
			/** @var mixed $occurrence sabre leaves current() untyped */
			$occurrence = $occurrences->current();
			if (!$occurrence instanceof \DateTimeInterface) {
				break;
			}
			$day = self::shiftDay(\DateTimeImmutable::createFromInterface($occurrence)->setTimezone($tz)->format('Y-m-d'), $gap);
			if ($day > $after) {
				$to = $day;
				break;
			}
		}
		if ($to === null) {
			return null;
		}

		self::shift($todo, self::daysBetween($from, $to), $tz);
		self::reopen($todo, $now);
		return ['ics' => $calendar->serialize(), 'from' => $from, 'to' => $to];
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
		self::shift($todo, self::daysBetween(self::day($current, $tz), $day), $tz);
		self::reopen($todo, $now);
		return $calendar->serialize();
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
