<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Tasks;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Habitica\Sync\DifficultyMap;
use OCA\Habitica\Sync\TaskMapper;
use Psr\Container\ContainerInterface;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;

/**
 * A user's task lists (VTODO calendars) and the tasks in them.
 *
 * Goes through the DAV app's CalDavBackend: the OCP calendar API can neither tell which calendars
 * hold tasks, create a calendar, nor update or delete an object. The methods used here are
 * unchanged across every supported server version.
 *
 * @psalm-type TaskListInfo = array{id: int, name: string, color: string|null, shared: bool}
 */
class TaskListStore {
	private const PROP_COMPONENTS = '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set';
	private const PROP_READ_ONLY = '{http://owncloud.org/ns}read-only';
	private const PROP_OWNER = '{http://owncloud.org/ns}owner-principal';
	private const PROP_DELETED_AT = '{http://nextcloud.com/ns}deleted-at';
	private const PROP_NAME = '{DAV:}displayname';
	private const PROP_COLOR = '{http://apple.com/ns/ical/}calendar-color';

	private ?CalDavBackend $backend = null;

	public function __construct(
		private ContainerInterface $container,
	) {
	}

	private function backend(): CalDavBackend {
		if ($this->backend === null) {
			$backend = $this->container->get(CalDavBackend::class);
			if (!$backend instanceof CalDavBackend) {
				throw new \RuntimeException('The calendar backend is not available');
			}
			$this->backend = $backend;
		}
		return $this->backend;
	}

	private static function principal(string $uid): string {
		return 'principals/users/' . $uid;
	}

	/**
	 * Task lists the user can add tasks to, in the order Calendar lists them.
	 *
	 * @return list<TaskListInfo>
	 */
	public function writableTaskLists(string $uid): array {
		$lists = [];
		$principal = self::principal($uid);
		foreach ($this->backend()->getCalendarsForUser($principal) as $calendar) {
			if (!$this->isWritableTaskList($calendar)) {
				continue;
			}
			$lists[] = [
				'id' => (int)$calendar['id'],
				'name' => self::str($calendar[self::PROP_NAME] ?? null) ?? self::str($calendar['uri'] ?? null) ?? '',
				'color' => self::str($calendar[self::PROP_COLOR] ?? null),
				'shared' => ($calendar[self::PROP_OWNER] ?? $principal) !== $principal,
			];
		}
		return $lists;
	}

	/**
	 * @param array<string, mixed> $calendar
	 */
	private function isWritableTaskList(array $calendar): bool {
		if (!empty($calendar[self::PROP_READ_ONLY]) || !empty($calendar[self::PROP_DELETED_AT])) {
			return false;
		}
		return in_array('VTODO', self::components($calendar[self::PROP_COMPONENTS] ?? null), true);
	}

	/**
	 * @return list<string>
	 */
	private static function components(mixed $property): array {
		if (!$property instanceof SupportedCalendarComponentSet) {
			return [];
		}
		return array_values(array_filter($property->getValue(), 'is_string'));
	}

	private static function int(mixed $value): int {
		return is_numeric($value) ? (int)$value : 0;
	}

	private static function str(mixed $value): ?string {
		return is_string($value) && $value !== '' ? $value : null;
	}

	/**
	 * Every task in a task list.
	 *
	 * @return list<NextcloudTask>
	 */
	public function tasks(int $calendarId, \DateTimeZone $tz = new \DateTimeZone('UTC'), DifficultyMap $difficulty = new DifficultyMap()): array {
		$uris = [];
		foreach ($this->backend()->getCalendarObjects($calendarId) as $object) {
			if (strtolower(self::str($object['component'] ?? null) ?? '') === 'vtodo') {
				$uris[] = self::str($object['uri'] ?? null) ?? '';
			}
		}

		$tasks = [];
		foreach (array_chunk(array_filter($uris), 100) as $chunk) {
			foreach ($this->backend()->getMultipleCalendarObjects($calendarId, $chunk) as $object) {
				$data = self::str($object['calendardata'] ?? null);
				$uri = self::str($object['uri'] ?? null);
				if ($data === null || $uri === null) {
					continue;
				}
				$task = TaskMapper::fromVTodo($calendarId, $uri, $data, self::int($object['lastmodified'] ?? null), $tz, $difficulty);
				if ($task !== null) {
					$tasks[] = $task;
				}
			}
		}
		return $tasks;
	}

	public function createTask(int $calendarId, string $objectUri, string $ics): void {
		$this->backend()->createCalendarObject($calendarId, $objectUri, $ics);
	}

	public function taskData(int $calendarId, string $objectUri): ?string {
		$object = $this->backend()->getCalendarObject($calendarId, $objectUri);
		return self::str(is_array($object) ? ($object['calendardata'] ?? null) : null);
	}

	public function updateTask(int $calendarId, string $objectUri, string $ics): void {
		$this->backend()->updateCalendarObject($calendarId, $objectUri, $ics);
	}

	/**
	 * Move a task to the calendar trash, where the user can still restore it.
	 */
	public function trashTask(int $calendarId, string $objectUri): void {
		if ($this->backend()->getCalendarObject($calendarId, $objectUri) !== null) {
			$this->backend()->deleteCalendarObject($calendarId, $objectUri);
		}
	}

	/**
	 * Whether the task list still exists outside the trash.
	 */
	public function exists(int $calendarId): bool {
		$calendar = $this->backend()->getCalendarById($calendarId);
		return is_array($calendar) && empty($calendar[self::PROP_DELETED_AT]);
	}

	/**
	 * Move a task to another task list under the same name. Creating the copy and removing the
	 * original works the same on every supported server, unlike the backend's own move.
	 *
	 * @return bool Whether the task was moved; false when it no longer exists or the name is taken
	 */
	public function moveTask(int $fromCalendarId, int $toCalendarId, string $objectUri): bool {
		$backend = $this->backend();
		$object = $backend->getCalendarObject($fromCalendarId, $objectUri);
		$data = self::str(is_array($object) ? ($object['calendardata'] ?? null) : null);
		if ($data === null || $backend->getCalendarObject($toCalendarId, $objectUri) !== null) {
			return false;
		}
		$backend->createCalendarObject($toCalendarId, $objectUri, $data);
		$backend->deleteCalendarObject($fromCalendarId, $objectUri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
		return true;
	}

	/**
	 * @return int The new task list's ID
	 */
	public function createTaskList(string $uid, string $name): int {
		$uri = 'habitica-' . bin2hex(random_bytes(6));
		return (int)$this->backend()->createCalendar(self::principal($uid), $uri, [
			self::PROP_NAME => $name,
			self::PROP_COMPONENTS => new SupportedCalendarComponentSet(['VTODO']),
		]);
	}
}
