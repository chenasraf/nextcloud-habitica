<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Util\Json;
use Sabre\VObject\Component\VAlarm;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VTodo;
use Sabre\VObject\Parameter;
use Sabre\VObject\ParseException;
use Sabre\VObject\Property;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Reader;

/**
 * Converts Nextcloud VTODOs and Habitica To-Dos to and from {@see TaskFields}.
 *
 * Due dates travel as a day in the user's time zone and reminders as exact moments (ADR 0007):
 * Habitica's apps show its due date as a day only, so a time of day lives in reminders instead.
 */
final class TaskMapper {
	/**
	 * Habitica aliases may only hold letters, digits, "-" and "_".
	 */
	private const ALIAS_PREFIX = 'nc-';
	private const MOMENT = 'Y-m-d\TH:i:s\Z';

	/**
	 * @return NextcloudTask|null Null when the object holds no VTODO or can't be parsed
	 */
	public static function fromVTodo(int $calendarId, string $objectUri, string $ics, int $lastModified, \DateTimeZone $tz = new \DateTimeZone('UTC'), DifficultyMap $difficulty = new DifficultyMap()): ?NextcloudTask {
		$todo = self::parse($ics)[1] ?? null;
		if ($todo === null) {
			return null;
		}

		$status = strtoupper(self::text($todo, 'STATUS'));
		$percent = (int)self::text($todo, 'PERCENT-COMPLETE');
		$completed = $status === 'COMPLETED' || isset($todo->COMPLETED) || $percent >= 100;
		[$due, $dueTime] = self::due($todo, $tz);

		return new NextcloudTask(
			calendarId: $calendarId,
			objectUri: $objectUri,
			uid: self::text($todo, 'UID'),
			fields: new TaskFields(
				title: trim(self::text($todo, 'SUMMARY')),
				notes: self::text($todo, 'DESCRIPTION'),
				completed: $completed,
				due: $due,
				reminders: array_values(self::alarms($todo)),
				difficulty: $difficulty->difficultyForPriority((int)self::text($todo, 'PRIORITY')),
				categories: self::categories($todo),
			),
			completed: $completed,
			cancelled: $status === 'CANCELLED',
			parentUid: self::parentUid($todo),
			lastModified: $lastModified,
			dueTime: $dueTime,
			recurring: isset($todo->RRULE),
			repeat: self::repeat($todo, $due, $tz),
		);
	}

	private static function repeat(VTodo $todo, ?string $due, \DateTimeZone $tz): ?RepeatRule {
		if (!isset($todo->RRULE)) {
			return null;
		}
		$start = self::property($todo, 'DTSTART');
		$startDay = $start instanceof DateTimeProperty
			? \DateTimeImmutable::createFromInterface($start->getDateTime($tz))->setTimezone($tz)->format('Y-m-d')
			: $due;
		return $startDay !== null ? new RepeatRule((string)$todo->RRULE, $startDay, $due !== null && $due !== $startDay) : null;
	}

	/**
	 * The new To-Do for a task, tagged with its list's List Tag.
	 *
	 * @param string|null $appReminder A reminder the app adds at the task's due time
	 * @return array<string, mixed>
	 */
	public static function newTodo(NextcloudTask $task, string $listTagId, \DateTimeZone $tz = new \DateTimeZone('UTC'), ?string $appReminder = null, ?TagBook $tags = null): array {
		return [
			'type' => 'todo',
			'text' => $task->fields->title,
			'notes' => Outline::join($task->fields->notes, $task->fields->outline),
			'alias' => self::alias($task->uid),
			'tags' => array_values(array_unique([$listTagId, ...($tags?->tagIds($task->fields->categories) ?? [])])),
		] + self::todoUpdate($task->fields, [TaskFields::DUE, TaskFields::REMINDERS, TaskFields::DIFFICULTY], $tz, [], $appReminder);
	}

	/**
	 * A new VTODO for a Habitica To-Do.
	 */
	public static function newVTodo(TaskFields $fields, string $uid, \DateTimeInterface $now, \DateTimeZone $tz = new \DateTimeZone('UTC'), DifficultyMap $difficulty = new DifficultyMap(), ?string $parentUid = null): string {
		$calendar = new VCalendar([
			'PRODID' => '-//Nextcloud//Habitica//EN',
		]);
		$properties = [
			'UID' => $uid,
			'DTSTAMP' => $now,
			'CREATED' => $now,
			'LAST-MODIFIED' => $now,
			'SUMMARY' => $fields->title,
			'STATUS' => $fields->completed ? 'COMPLETED' : 'NEEDS-ACTION',
		];
		if ($fields->completed) {
			$properties['COMPLETED'] = $now;
			$properties['PERCENT-COMPLETE'] = 100;
		}
		if ($parentUid !== null) {
			$properties['RELATED-TO'] = $parentUid;
		}
		if ($fields->notes !== '') {
			$properties['DESCRIPTION'] = $fields->notes;
		}
		$component = $calendar->add('VTODO', $properties);
		if ($component instanceof VTodo) {
			self::writeDue($component, $fields->due, $tz);
			self::writeAlarms($component, $fields->reminders, $fields->title);
			self::writePriority($component, $fields->difficulty, $difficulty);
			self::writeCategories($component, $fields->categories);
		}
		return $calendar->serialize();
	}

	/**
	 * A new Recurring Task for a Daily: due on $day, which must be a day the Daily is due, and
	 * repeating by $rule from there. The start is the same day, since a repeat rule counts from it.
	 */
	public static function newRecurringVTodo(TaskFields $fields, string $uid, \DateTimeInterface $now, string $rule, string $day, \DateTimeZone $tz = new \DateTimeZone('UTC'), DifficultyMap $difficulty = new DifficultyMap()): string {
		$ics = self::newVTodo(new TaskFields($fields->title, $fields->notes, false, $day, $fields->reminders, $fields->difficulty, $fields->categories), $uid, $now, $tz, $difficulty);
		[$calendar, $todo] = self::parse($ics) ?? [null, null];
		$start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $tz);
		if ($calendar === null || $todo === null || $start === false) {
			return $ics;
		}
		$todo->add('DTSTART', $start, ['VALUE' => 'DATE']);
		$todo->add('RRULE', $rule);
		return $calendar->serialize();
	}

	/**
	 * Write the given fields into an existing VTODO, leaving everything else in it as it was.
	 *
	 * @param list<string> $fields Which of {@see TaskFields}' fields to write
	 * @return string|null The updated object, or null when it holds no VTODO
	 */
	public static function applyToVTodo(string $ics, TaskFields $values, array $fields, \DateTimeInterface $now, \DateTimeZone $tz = new \DateTimeZone('UTC'), DifficultyMap $difficulty = new DifficultyMap()): ?string {
		[$calendar, $todo] = self::parse($ics) ?? [null, null];
		if ($calendar === null || $todo === null) {
			return null;
		}

		if (in_array(TaskFields::TITLE, $fields, true)) {
			self::set($todo, 'SUMMARY', $values->title);
		}
		if (in_array(TaskFields::NOTES, $fields, true)) {
			if ($values->notes === '') {
				$todo->remove('DESCRIPTION');
			} else {
				self::set($todo, 'DESCRIPTION', $values->notes);
			}
		}
		if (in_array(TaskFields::COMPLETED, $fields, true)) {
			if ($values->completed) {
				self::set($todo, 'STATUS', 'COMPLETED');
				self::set($todo, 'COMPLETED', $now);
				self::set($todo, 'PERCENT-COMPLETE', 100);
			} else {
				self::set($todo, 'STATUS', 'NEEDS-ACTION');
				$todo->remove('COMPLETED');
				$todo->remove('PERCENT-COMPLETE');
			}
		}
		if (in_array(TaskFields::DUE, $fields, true)) {
			self::writeDue($todo, $values->due, $tz);
		}
		if (in_array(TaskFields::REMINDERS, $fields, true)) {
			self::writeAlarms($todo, $values->reminders, $values->title);
		}
		if (in_array(TaskFields::DIFFICULTY, $fields, true)) {
			self::writePriority($todo, $values->difficulty, $difficulty);
		}
		if (in_array(TaskFields::CATEGORIES, $fields, true)) {
			self::writeCategories($todo, $values->categories);
		}
		self::set($todo, 'LAST-MODIFIED', $now);
		self::set($todo, 'DTSTAMP', $now);

		return $calendar->serialize();
	}

	/**
	 * The To-Do update for $fields; completion is scored separately.
	 *
	 * @param list<string> $fields
	 * @param array<array-key, mixed> $current The To-Do as it is, so reminders that stay keep their IDs
	 * @param string|null $appReminder A reminder the app adds at the task's due time
	 * @return array<string, mixed>
	 */
	public static function todoUpdate(TaskFields $values, array $fields, \DateTimeZone $tz = new \DateTimeZone('UTC'), array $current = [], ?string $appReminder = null, ?TagBook $tags = null): array {
		$update = [];
		if (in_array(TaskFields::TITLE, $fields, true)) {
			$update['text'] = $values->title;
		}
		if (in_array(TaskFields::NOTES, $fields, true) || in_array(TaskFields::OUTLINE, $fields, true)) {
			$update['notes'] = Outline::join($values->notes, $values->outline);
		}
		if (in_array(TaskFields::DUE, $fields, true)) {
			$midnight = $values->due !== null ? \DateTimeImmutable::createFromFormat('!Y-m-d', $values->due, $tz) : false;
			$update['date'] = $midnight !== false
				? $midnight->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z')
				: null;
		}
		if (in_array(TaskFields::REMINDERS, $fields, true)) {
			$ids = [];
			foreach (self::todoReminders($current) as $id => $moment) {
				$ids[$moment] = $id;
			}
			$moments = $values->reminders;
			if ($appReminder !== null) {
				$moments[] = $appReminder;
			}
			$reminders = [];
			foreach (array_unique($moments) as $moment) {
				$reminder = ['time' => self::habiticaTime($moment)];
				if (isset($ids[$moment])) {
					$reminder['id'] = $ids[$moment];
				}
				$reminders[] = $reminder;
			}
			$update['reminders'] = $reminders;
		}
		if (in_array(TaskFields::DIFFICULTY, $fields, true) && $values->difficulty !== null) {
			$update['priority'] = DifficultyMap::habiticaPriority($values->difficulty);
		}
		if (in_array(TaskFields::CATEGORIES, $fields, true) && $tags !== null) {
			$update['tags'] = array_values(array_unique([...$tags->listTagsAmong(self::todoTags($current)), ...$tags->tagIds($values->categories)]));
		}
		return $update;
	}

	/**
	 * @param array<array-key, mixed> $todo
	 * @param string|null $appReminder The reminder the app added itself, left out as it never syncs back
	 */
	public static function todoFields(array $todo, \DateTimeZone $tz = new \DateTimeZone('UTC'), ?string $appReminder = null, ?TagBook $tags = null): TaskFields {
		$date = Json::stringAt($todo, 'date');
		$time = $date !== null ? strtotime($date) : false;
		$due = $time !== false
			? (new \DateTimeImmutable('@' . $time))->setTimezone($tz)->format('Y-m-d')
			: null;

		$notes = Outline::split(Json::stringAt($todo, 'notes') ?? '');

		return new TaskFields(
			title: Json::stringAt($todo, 'text') ?? '',
			notes: $notes['notes'],
			completed: ($todo['completed'] ?? false) === true,
			due: $due,
			reminders: array_values(array_filter(self::todoReminders($todo), fn (string $moment): bool => $moment !== $appReminder)),
			difficulty: DifficultyMap::fromHabiticaPriority($todo['priority'] ?? null),
			categories: $tags?->categories(self::todoTags($todo)) ?? [],
			outline: $notes['outline'],
		);
	}

	/**
	 * @param array<array-key, mixed> $todo
	 * @return int When the To-Do was last edited, as a Unix timestamp; 0 when unknown
	 */
	public static function todoModified(array $todo): int {
		$updated = Json::stringAt($todo, 'updatedAt');
		$time = $updated !== null ? strtotime($updated) : false;
		return $time !== false ? $time : 0;
	}

	/**
	 * A stable Habitica alias for a task, so a To-Do created for it can be found again even if
	 * recording its Link failed.
	 */
	public static function alias(string $taskUid): string {
		return self::ALIAS_PREFIX . hash('xxh128', $taskUid);
	}

	public static function isOwnAlias(string $alias): bool {
		return str_starts_with($alias, self::ALIAS_PREFIX);
	}

	/**
	 * @param array<array-key, mixed> $todo
	 * @return array<string, string> Moment by reminder ID
	 */
	private static function todoReminders(array $todo): array {
		$moments = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($todo['reminders'] ?? null) as $reminder) {
			$reminder = Json::asArray($reminder);
			$time = Json::stringAt($reminder, 'time');
			$timestamp = $time !== null ? strtotime($time) : false;
			if ($timestamp !== false) {
				$moments[Json::stringAt($reminder, 'id') ?? ('new-' . count($moments))] = gmdate(self::MOMENT, $timestamp);
			}
		}
		return $moments;
	}

	private static function habiticaTime(string $moment): string {
		$timestamp = strtotime($moment);
		return gmdate('Y-m-d\TH:i:s.000\Z', $timestamp !== false ? $timestamp : 0);
	}

	/**
	 * @return array{string|null, string|null} The due day in $tz, and the exact due moment when DUE has a time
	 */
	private static function due(VTodo $todo, \DateTimeZone $tz): array {
		$due = self::property($todo, 'DUE');
		if (!$due instanceof DateTimeProperty) {
			return [null, null];
		}
		$moment = \DateTimeImmutable::createFromInterface($due->getDateTime($tz))->setTimezone($tz);
		return [
			$moment->format('Y-m-d'),
			$due->hasTime() ? $moment->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT) : null,
		];
	}

	/**
	 * When each alarm goes off, by its position among the task's alarms.
	 *
	 * @return array<int, string>
	 */
	private static function alarms(VTodo $todo): array {
		$moments = [];
		/** @psalm-suppress MixedAssignment sabre types select() as a plain array */
		foreach ($todo->select('VALARM') as $index => $alarm) {
			if (!$alarm instanceof VAlarm) {
				continue;
			}
			try {
				$moments[(int)$index] = $alarm->getEffectiveTriggerTime()->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT);
			} catch (\Throwable) {
				// An alarm relative to a start or due time the task doesn't have never goes off.
			}
		}
		return $moments;
	}

	private static function writeDue(VTodo $todo, ?string $day, \DateTimeZone $tz): void {
		$current = self::property($todo, 'DUE');
		$todo->remove('DUE');
		if ($day === null) {
			return;
		}
		if ($current instanceof DateTimeProperty && $current->hasTime()) {
			// Keep the time of day; Habitica only knows the day.
			$time = \DateTimeImmutable::createFromInterface($current->getDateTime($tz))->setTimezone($tz)->format('H:i:s');
			$moment = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $day . ' ' . $time, $tz);
			if ($moment !== false) {
				$todo->add('DUE', $moment);
				return;
			}
		}
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $tz);
		if ($date !== false) {
			$todo->add('DUE', $date, ['VALUE' => 'DATE']);
		}
	}

	/**
	 * Make the task's alarms go off at exactly these moments: alarms already going off at one of them
	 * stay as they are, so an alarm relative to the due time stays relative.
	 *
	 * @param list<string> $moments
	 */
	private static function writeAlarms(VTodo $todo, array $moments, string $title): void {
		$existing = self::alarms($todo);
		$keep = [];
		foreach ($existing as $index => $moment) {
			if (in_array($moment, $moments, true) && !in_array($moment, $keep, true)) {
				$keep[$index] = $moment;
			}
		}

		/** @psalm-suppress MixedAssignment sabre types select() as a plain array */
		foreach ($todo->select('VALARM') as $index => $alarm) {
			if (!isset($keep[(int)$index]) && $alarm instanceof VAlarm) {
				$todo->remove($alarm);
			}
		}

		foreach ($moments as $moment) {
			if (in_array($moment, $keep, true)) {
				continue;
			}
			$at = \DateTimeImmutable::createFromFormat(self::MOMENT, $moment, new \DateTimeZone('UTC'));
			if ($at === false) {
				continue;
			}
			$alarm = $todo->add('VALARM', ['ACTION' => 'DISPLAY', 'DESCRIPTION' => $title !== '' ? $title : 'Reminder']);
			if ($alarm instanceof VAlarm) {
				$alarm->add('TRIGGER', $at, ['VALUE' => 'DATE-TIME']);
			}
		}
	}

	/**
	 * The times of day ("HH:MM", in $tz) a task's reminders go off, the way a Daily keeps them.
	 *
	 * @return list<string>
	 */
	public static function reminderTimes(TaskFields $fields, \DateTimeZone $tz): array {
		$times = [];
		foreach ($fields->reminders as $moment) {
			$at = \DateTimeImmutable::createFromFormat(self::MOMENT, $moment, new \DateTimeZone('UTC'));
			if ($at !== false) {
				$times[] = $at->setTimezone($tz)->format('H:i');
			}
		}
		$times = array_values(array_unique($times));
		sort($times);
		return $times;
	}

	/**
	 * The times of day ("HH:MM", in $tz) a Daily's reminders go off. Habitica keeps a whole moment
	 * for each, of which only the time of day counts.
	 *
	 * @param array<array-key, mixed> $daily
	 * @return array<string, string> Time of day by reminder ID
	 */
	public static function dailyReminderTimes(array $daily, \DateTimeZone $tz): array {
		$times = [];
		foreach (self::todoReminders($daily) as $id => $moment) {
			$at = \DateTimeImmutable::createFromFormat(self::MOMENT, $moment, new \DateTimeZone('UTC'));
			if ($at !== false) {
				$times[(string)$id] = $at->setTimezone($tz)->format('H:i');
			}
		}
		asort($times);
		return $times;
	}

	/**
	 * A Daily's reminders at these times of day, keeping the IDs of those it already has.
	 *
	 * @param list<string> $times "HH:MM" in $tz
	 * @param array<array-key, mixed> $daily The Daily as it is
	 * @param string $day Any day ("YYYY-MM-DD"); Habitica only reads the time of day
	 * @return list<array{time: string, id?: string}>
	 */
	public static function dailyReminders(array $times, array $daily, \DateTimeZone $tz, string $day): array {
		$ids = array_flip(self::dailyReminderTimes($daily, $tz));
		$reminders = [];
		foreach (array_unique($times) as $time) {
			$at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day . ' ' . $time, $tz);
			if ($at === false) {
				continue;
			}
			$reminder = ['time' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.000\\Z')];
			if (isset($ids[$time])) {
				$reminder['id'] = $ids[$time];
			}
			$reminders[] = $reminder;
		}
		return $reminders;
	}

	/**
	 * Give a Recurring Task alarms at these times of day, relative to its due time so they repeat
	 * with it. Alarms already going off at one of the times stay as they are.
	 *
	 * @param list<string> $times "HH:MM" in $tz
	 * @return string|null The updated object, or null when it has no due time
	 */
	public static function applyReminderTimes(string $ics, array $times, \DateTimeZone $tz, \DateTimeInterface $now): ?string {
		[$calendar, $todo] = self::parse($ics) ?? [null, null];
		$due = $todo !== null ? self::property($todo, 'DUE') : null;
		if ($calendar === null || $todo === null || !$due instanceof DateTimeProperty || !$due->hasTime()) {
			return null;
		}
		$dueAt = \DateTimeImmutable::createFromInterface($due->getDateTime($tz))->setTimezone($tz);

		$kept = [];
		$title = self::text($todo, 'SUMMARY');
		/** @psalm-suppress MixedAssignment sabre types select() as a plain array */
		foreach ($todo->select('VALARM') as $alarm) {
			if (!$alarm instanceof VAlarm) {
				continue;
			}
			try {
				$time = \DateTimeImmutable::createFromInterface($alarm->getEffectiveTriggerTime())->setTimezone($tz)->format('H:i');
			} catch (\Throwable) {
				$time = null;
			}
			if ($time !== null && in_array($time, $times, true) && !in_array($time, $kept, true)) {
				$kept[] = $time;
			} else {
				$todo->remove($alarm);
			}
		}

		foreach (array_unique($times) as $time) {
			[$hours, $minutes] = array_map('intval', explode(':', $time) + [1 => '0']);
			if (in_array($time, $kept, true)) {
				continue;
			}
			$offset = ($hours * 60 + $minutes) - ((int)$dueAt->format('G') * 60 + (int)$dueAt->format('i'));
			$alarm = $todo->add('VALARM', ['ACTION' => 'DISPLAY', 'DESCRIPTION' => $title !== '' ? $title : 'Reminder']);
			if ($alarm instanceof VAlarm) {
				$alarm->add('TRIGGER', ($offset < 0 ? '-' : '') . 'PT' . intdiv(abs($offset), 60) . 'H' . (abs($offset) % 60) . 'M', ['RELATED' => 'END']);
			}
		}
		self::set($todo, 'LAST-MODIFIED', $now);
		self::set($todo, 'DTSTAMP', $now);
		return $calendar->serialize();
	}

	/**
	 * The tag IDs a To-Do carries.
	 *
	 * @param array<array-key, mixed> $todo
	 * @return list<string>
	 */
	public static function todoTags(array $todo): array {
		$tags = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($todo['tags'] ?? null) as $tag) {
			if (is_string($tag) && $tag !== '') {
				$tags[] = $tag;
			}
		}
		return $tags;
	}

	/**
	 * @return list<string>
	 */
	private static function categories(VTodo $todo): array {
		$names = [];
		/** @psalm-suppress MixedAssignment sabre types select() as a plain array */
		foreach ($todo->select('CATEGORIES') as $property) {
			if ($property instanceof Property) {
				foreach ($property->getParts() as $part) {
					if (is_string($part)) {
						$names[] = $part;
					}
				}
			}
		}
		return $names;
	}

	/**
	 * @param list<string> $categories
	 */
	private static function writeCategories(VTodo $todo, array $categories): void {
		$todo->remove('CATEGORIES');
		if ($categories !== []) {
			$todo->add('CATEGORIES', $categories);
		}
	}

	private static function writePriority(VTodo $todo, ?string $difficulty, DifficultyMap $map): void {
		if ($difficulty === null) {
			return;
		}
		$priority = $map->priorityForDifficulty($difficulty);
		if ($priority === 0) {
			$todo->remove('PRIORITY');
		} else {
			self::set($todo, 'PRIORITY', $priority);
		}
	}

	private static function set(VTodo $todo, string $property, string|int|\DateTimeInterface $value): void {
		$todo->remove($property);
		$todo->add($property, $value);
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

	private static function property(VTodo $todo, string $name): ?Property {
		/** @psalm-suppress MixedAssignment sabre types select() as a plain array */
		foreach ($todo->select($name) as $property) {
			if ($property instanceof Property) {
				return $property;
			}
		}
		return null;
	}

	private static function text(VTodo $todo, string $property): string {
		$value = $todo->__get($property);
		return $value instanceof Property ? (string)$value : '';
	}

	private static function parentUid(VTodo $todo): ?string {
		/** @psalm-suppress MixedAssignment sabre types select() as a plain array */
		foreach ($todo->select('RELATED-TO') as $related) {
			if (!$related instanceof Property || (string)$related === '') {
				continue;
			}
			$reltype = $related->offsetExists('RELTYPE') ? $related->offsetGet('RELTYPE') : null;
			$type = $reltype instanceof Parameter ? strtoupper((string)$reltype->getValue()) : 'PARENT';
			if ($type === 'PARENT') {
				return (string)$related;
			}
		}
		return null;
	}
}
