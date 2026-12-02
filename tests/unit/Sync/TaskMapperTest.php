<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\TaskFields;
use OCA\Habitica\Sync\TaskMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TaskMapperTest extends TestCase {
	private static function ics(string $todoBody): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VTODO\r\n"
			. "UID:task-1\r\nDTSTAMP:20261202T100000Z\r\n" . $todoBody
			. "END:VTODO\r\nEND:VCALENDAR\r\n";
	}

	public function testReadsTitleAndNotes(): void {
		$task = TaskMapper::fromVTodo(7, 'task-1.ics', self::ics("SUMMARY: Buy milk \r\nDESCRIPTION:Two litres\\, please\r\n"), 123);

		$this->assertNotNull($task);
		$this->assertSame(7, $task->calendarId);
		$this->assertSame('task-1.ics', $task->objectUri);
		$this->assertSame('task-1', $task->uid);
		$this->assertEquals(new TaskFields('Buy milk', 'Two litres, please'), $task->fields);
		$this->assertSame(123, $task->lastModified);
		$this->assertTrue($task->isOpen());
		$this->assertFalse($task->isSubtask());
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function completionCases(): array {
		return [
			'needs action' => ["STATUS:NEEDS-ACTION\r\n", true],
			'in process' => ["STATUS:IN-PROCESS\r\nPERCENT-COMPLETE:40\r\n", true],
			'completed status' => ["STATUS:COMPLETED\r\n", false],
			'completed timestamp only' => ["COMPLETED:20261201T100000Z\r\n", false],
			'fully done percentage' => ["PERCENT-COMPLETE:100\r\n", false],
			'cancelled' => ["STATUS:CANCELLED\r\n", false],
		];
	}

	#[DataProvider('completionCases')]
	public function testOpenness(string $properties, bool $open): void {
		$task = TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:x\r\n" . $properties), 0);

		$this->assertNotNull($task);
		$this->assertSame($open, $task->isOpen());
	}

	public function testParentRelationMakesASubtask(): void {
		$task = TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:x\r\nRELATED-TO:parent-uid\r\n"), 0);

		$this->assertSame('parent-uid', $task?->parentUid);
		$this->assertTrue($task?->isSubtask());
	}

	public function testSiblingRelationIsNotAParent(): void {
		$task = TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:x\r\nRELATED-TO;RELTYPE=SIBLING:other\r\n"), 0);

		$this->assertFalse($task?->isSubtask());
	}

	public function testEventsAndGarbageAreIgnored(): void {
		$event = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:e\r\nDTSTART:20261202T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

		$this->assertNull(TaskMapper::fromVTodo(1, 'e.ics', $event, 0));
		$this->assertNull(TaskMapper::fromVTodo(1, 'x.ics', 'not a calendar', 0));
	}

	public function testNewTodoCarriesTheListTagAndAStableAlias(): void {
		$task = TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:Buy milk\r\nDESCRIPTION:Two litres\r\n"), 0);
		$this->assertNotNull($task);

		$todo = TaskMapper::newTodo($task, 'tag-1');

		$this->assertSame('todo', $todo['type']);
		$this->assertSame('Buy milk', $todo['text']);
		$this->assertSame('Two litres', $todo['notes']);
		$this->assertSame(['tag-1'], $todo['tags']);
		$this->assertSame(TaskMapper::alias('task-1'), $todo['alias']);
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $todo['alias']);
	}

	public function testAliasDependsOnlyOnTheTaskUid(): void {
		$this->assertSame(TaskMapper::alias('abc'), TaskMapper::alias('abc'));
		$this->assertNotSame(TaskMapper::alias('abc'), TaskMapper::alias('abd'));
	}

	public function testNewVTodoReadsBackAsAnOpenTask(): void {
		$ics = TaskMapper::newVTodo(new TaskFields('Water plants', "Balcony, too\nAnd the kitchen"), 'uid-1', new \DateTimeImmutable('@1800000000'));

		$task = TaskMapper::fromVTodo(3, 'uid-1.ics', $ics, 0);

		$this->assertNotNull($task);
		$this->assertSame('uid-1', $task->uid);
		$this->assertEquals(new TaskFields('Water plants', "Balcony, too\nAnd the kitchen"), $task->fields);
		$this->assertTrue($task->isOpen());
		$this->assertStringNotContainsString('DESCRIPTION', TaskMapper::newVTodo(new TaskFields('x'), 'u', new \DateTimeImmutable()));
	}

	public function testTodoFields(): void {
		$this->assertEquals(new TaskFields('Buy milk', 'note'), TaskMapper::todoFields(['text' => 'Buy milk', 'notes' => 'note']));
		$this->assertEquals(new TaskFields('', ''), TaskMapper::todoFields(['text' => null]));
	}

	public function testHashesChangeOnlyForTheChangedField(): void {
		$before = (new TaskFields('Buy milk', 'note'))->hashes();
		$after = (new TaskFields('Buy oat milk', 'note'))->hashes();

		$this->assertNotSame($before['title'], $after['title']);
		$this->assertSame($before['notes'], $after['notes']);
	}
}
