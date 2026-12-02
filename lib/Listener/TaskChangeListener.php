<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Listener;

use OCA\Habitica\Sync\TaskPusher;
use OCA\Habitica\Util\Json;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Pushes a task to Habitica as soon as it is created or edited in a Synced List.
 *
 * Registered for both the OCP calendar object events (Nextcloud 32 onwards) and the dav app's own
 * on older servers; both carry the calendar ID and the object's row, so they're read the same way.
 *
 * @template-implements IEventListener<Event>
 * @psalm-api
 */
class TaskChangeListener implements IEventListener {
	public function __construct(
		private TaskPusher $pusher,
	) {
	}

	public function handle(Event $event): void {
		if (!method_exists($event, 'getCalendarId') || !method_exists($event, 'getObjectData')) {
			return;
		}
		$calendarId = $event->getCalendarId();
		$object = $event->getObjectData();
		if (!is_int($calendarId) || !is_array($object)) {
			return;
		}
		if (strtolower(Json::stringAt($object, 'component') ?? 'vtodo') !== 'vtodo') {
			return;
		}
		$uri = Json::stringAt($object, 'uri');
		if ($uri !== null) {
			$this->pusher->push($calendarId, self::originalUri($uri), $this->removes());
		}
	}

	protected function removes(): bool {
		return false;
	}

	/**
	 * The calendar trash keeps a removed object under "<name>-deleted.ics"; the Link knows it by the
	 * name it had.
	 */
	private static function originalUri(string $uri): string {
		return str_ends_with($uri, '-deleted.ics') ? substr($uri, 0, -strlen('-deleted.ics')) . '.ics' : $uri;
	}
}
