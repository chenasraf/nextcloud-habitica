<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Listener;

use OCA\Habitica\Listener\TaskChangeListener;
use OCA\Habitica\Listener\TaskRemovedListener;
use OCA\Habitica\Sync\TaskPusher;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;

class TaskChangeListenerTest extends TestCase {
	/**
	 * @param array<string, mixed> $object
	 */
	private static function event(int $calendarId, array $object): Event {
		return new class($calendarId, $object) extends Event {
			/** @param array<string, mixed> $object */
			public function __construct(
				private int $calendarId,
				private array $object,
			) {
				parent::__construct();
			}

			public function getCalendarId(): int {
				return $this->calendarId;
			}

			/** @return array<string, mixed> */
			public function getObjectData(): array {
				return $this->object;
			}
		};
	}

	public function testChangedTaskIsPushed(): void {
		$pusher = $this->createMock(TaskPusher::class);
		$pusher->expects($this->once())->method('push')->with(7, 'a.ics', false);

		(new TaskChangeListener($pusher))->handle(self::event(7, ['uri' => 'a.ics', 'component' => 'vtodo']));
	}

	public function testTrashedTaskIsPushedAsRemovedUnderItsOriginalName(): void {
		$pusher = $this->createMock(TaskPusher::class);
		$pusher->expects($this->once())->method('push')->with(7, 'a.ics', true);

		(new TaskRemovedListener($pusher))->handle(self::event(7, ['uri' => 'a-deleted.ics', 'component' => 'vtodo']));
	}

	public function testEventsAndUnrelatedEventsAreIgnored(): void {
		$pusher = $this->createMock(TaskPusher::class);
		$pusher->expects($this->never())->method('push');
		$listener = new TaskChangeListener($pusher);

		$listener->handle(self::event(7, ['uri' => 'meeting.ics', 'component' => 'vevent']));
		$listener->handle(new Event());
	}
}
