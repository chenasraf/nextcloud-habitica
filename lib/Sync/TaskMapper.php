<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Util\Json;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VTodo;
use Sabre\VObject\Parameter;
use Sabre\VObject\ParseException;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;

/**
 * Converts Nextcloud VTODOs and Habitica To-Dos to and from {@see TaskFields}.
 */
final class TaskMapper {
	/**
	 * Habitica aliases may only hold letters, digits, "-" and "_".
	 */
	private const ALIAS_PREFIX = 'nc-';

	/**
	 * @return NextcloudTask|null Null when the object holds no VTODO or can't be parsed
	 */
	public static function fromVTodo(int $calendarId, string $objectUri, string $ics, int $lastModified): ?NextcloudTask {
		try {
			$calendar = Reader::read($ics);
		} catch (ParseException) {
			return null;
		}
		if (!$calendar instanceof VCalendar) {
			return null;
		}
		$todo = $calendar->getBaseComponent('VTODO');
		if (!$todo instanceof VTodo) {
			return null;
		}

		$status = strtoupper(self::text($todo, 'STATUS'));
		$percent = (int)self::text($todo, 'PERCENT-COMPLETE');
		$completed = $status === 'COMPLETED' || isset($todo->COMPLETED) || $percent >= 100;

		return new NextcloudTask(
			calendarId: $calendarId,
			objectUri: $objectUri,
			uid: self::text($todo, 'UID'),
			fields: new TaskFields(
				title: trim(self::text($todo, 'SUMMARY')),
				notes: self::text($todo, 'DESCRIPTION'),
			),
			completed: $completed,
			cancelled: $status === 'CANCELLED',
			parentUid: self::parentUid($todo),
			lastModified: $lastModified,
		);
	}

	/**
	 * The new To-Do for a task, tagged with its list's List Tag.
	 *
	 * @return array{type: 'todo', text: string, notes: string, alias: string, tags: list<string>}
	 */
	public static function newTodo(NextcloudTask $task, string $listTagId): array {
		return [
			'type' => 'todo',
			'text' => $task->fields->title,
			'notes' => $task->fields->notes,
			'alias' => self::alias($task->uid),
			'tags' => [$listTagId],
		];
	}

	/**
	 * A new VTODO for a Habitica To-Do.
	 */
	public static function newVTodo(TaskFields $fields, string $uid, \DateTimeInterface $now): string {
		$calendar = new VCalendar([
			'PRODID' => '-//Nextcloud//Habitica//EN',
		]);
		$properties = [
			'UID' => $uid,
			'DTSTAMP' => $now,
			'CREATED' => $now,
			'LAST-MODIFIED' => $now,
			'SUMMARY' => $fields->title,
			'STATUS' => 'NEEDS-ACTION',
		];
		if ($fields->notes !== '') {
			$properties['DESCRIPTION'] = $fields->notes;
		}
		$calendar->add('VTODO', $properties);
		return $calendar->serialize();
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
	 */
	public static function todoFields(array $todo): TaskFields {
		return new TaskFields(
			title: Json::stringAt($todo, 'text') ?? '',
			notes: Json::stringAt($todo, 'notes') ?? '',
		);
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
