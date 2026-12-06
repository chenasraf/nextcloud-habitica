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
		$this->assertEquals(new TaskFields('Buy milk', 'Two litres, please', difficulty: 'trivial'), $task->fields);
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
		$this->assertEquals(new TaskFields('Water plants', "Balcony, too\nAnd the kitchen", difficulty: 'trivial'), $task->fields);
		$this->assertTrue($task->isOpen());
		$this->assertStringNotContainsString('DESCRIPTION', TaskMapper::newVTodo(new TaskFields('x'), 'u', new \DateTimeImmutable()));
	}

	public function testTodoFields(): void {
		$this->assertEquals(new TaskFields('Buy milk', 'note', difficulty: 'easy'), TaskMapper::todoFields(['text' => 'Buy milk', 'notes' => 'note']));
		$this->assertEquals(new TaskFields('Buy milk', '', true, difficulty: 'easy'), TaskMapper::todoFields(['text' => 'Buy milk', 'completed' => true]));
		$this->assertEquals(new TaskFields('', '', difficulty: 'easy'), TaskMapper::todoFields(['text' => null]));
	}

	public function testApplyingFieldsKeepsEverythingElse(): void {
		$ics = self::ics("SUMMARY:Buy milk\r\nDESCRIPTION:old\r\nDUE;VALUE=DATE:20261205\r\nCATEGORIES:errands\r\nPRIORITY:1\r\n");
		$now = new \DateTimeImmutable('@1800000000');

		$updated = TaskMapper::applyToVTodo($ics, new TaskFields('Buy oat milk', 'new', true), ['title', 'completed'], $now);

		$this->assertNotNull($updated);
		$task = TaskMapper::fromVTodo(1, 'a.ics', $updated, 0);
		$this->assertEquals(new TaskFields('Buy oat milk', 'old', true, '2026-12-05', difficulty: 'hard', categories: ['errands']), $task?->fields, 'notes were not asked for');
		$this->assertStringContainsString('DUE;VALUE=DATE:20261205', $updated);
		$this->assertStringContainsString('CATEGORIES:errands', $updated);
		$this->assertStringContainsString('PRIORITY:1', $updated);
		$this->assertStringContainsString('STATUS:COMPLETED', $updated);
		$this->assertStringContainsString('PERCENT-COMPLETE:100', $updated);
		$this->assertStringContainsString('LAST-MODIFIED:20270115T080000Z', $updated);
	}

	public function testReopeningClearsTheCompletion(): void {
		$ics = self::ics("SUMMARY:x\r\nSTATUS:COMPLETED\r\nCOMPLETED:20261201T100000Z\r\nPERCENT-COMPLETE:100\r\n");

		$updated = TaskMapper::applyToVTodo($ics, new TaskFields('x'), ['completed'], new \DateTimeImmutable());

		$task = TaskMapper::fromVTodo(1, 'a.ics', (string)$updated, 0);
		$this->assertTrue($task?->isOpen());
		$this->assertStringNotContainsString('PERCENT-COMPLETE', (string)$updated);
	}

	public function testClearingNotesRemovesTheDescription(): void {
		$updated = TaskMapper::applyToVTodo(self::ics("SUMMARY:x\r\nDESCRIPTION:gone\r\n"), new TaskFields('x', ''), ['notes'], new \DateTimeImmutable());

		$this->assertStringNotContainsString('DESCRIPTION', (string)$updated);
	}

	public function testTodoUpdateHoldsOnlyTextFields(): void {
		$values = new TaskFields('Title', 'Notes', true);

		$this->assertSame(['text' => 'Title'], TaskMapper::todoUpdate($values, ['title', 'completed']));
		$this->assertSame(['notes' => 'Notes'], TaskMapper::todoUpdate($values, ['notes']));
		$this->assertSame([], TaskMapper::todoUpdate($values, ['completed']));
	}

	public function testDueDayIsReadInTheUsersTimeZone(): void {
		$jerusalem = new \DateTimeZone('Asia/Jerusalem');
		$lateEvening = TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:x\r\nDUE;TZID=Asia/Jerusalem:20261205T233000\r\n"), 0, $jerusalem);
		$dateOnly = TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:x\r\nDUE;VALUE=DATE:20261205\r\n"), 0, $jerusalem);
		$utc = TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:x\r\nDUE:20261205T223000Z\r\n"), 0, $jerusalem);

		$this->assertSame('2026-12-05', $lateEvening?->fields->due);
		$this->assertSame('2026-12-05T21:30:00Z', $lateEvening?->dueTime);
		$this->assertSame('2026-12-05', $dateOnly?->fields->due);
		$this->assertNull($dateOnly?->dueTime);
		$this->assertSame('2026-12-06', $utc?->fields->due, '22:30 UTC is already the 6th in Jerusalem');
	}

	public function testHabiticaDateIsReadInTheUsersTimeZone(): void {
		$jerusalem = new \DateTimeZone('Asia/Jerusalem');

		$this->assertSame('2026-12-05', TaskMapper::todoFields(['date' => '2026-12-04T22:00:00.000Z'], $jerusalem)->due);
		$this->assertNull(TaskMapper::todoFields(['date' => null], $jerusalem)->due);
	}

	public function testDueDayIsWrittenAsMidnightInTheUsersTimeZone(): void {
		$update = TaskMapper::todoUpdate(new TaskFields('x', due: '2026-12-05'), ['due'], new \DateTimeZone('Asia/Jerusalem'));
		$this->assertSame('2026-12-04T22:00:00.000Z', $update['date']);

		$this->assertNull(TaskMapper::todoUpdate(new TaskFields('x'), ['due'])['date']);
	}

	public function testChangingTheDayKeepsTheTimeOfDay(): void {
		$jerusalem = new \DateTimeZone('Asia/Jerusalem');
		$ics = self::ics("SUMMARY:x\r\nDUE;TZID=Asia/Jerusalem:20261205T140000\r\n");

		$updated = (string)TaskMapper::applyToVTodo($ics, new TaskFields('x', due: '2026-12-08'), ['due'], new \DateTimeImmutable(), $jerusalem);

		$task = TaskMapper::fromVTodo(1, 'a.ics', $updated, 0, $jerusalem);
		$this->assertSame('2026-12-08', $task?->fields->due);
		$this->assertSame('2026-12-08T12:00:00Z', $task?->dueTime);
	}

	public function testDayWithoutATimeStaysADate(): void {
		$updated = (string)TaskMapper::applyToVTodo(self::ics("SUMMARY:x\r\n"), new TaskFields('x', due: '2026-12-08'), ['due'], new \DateTimeImmutable());

		$this->assertStringContainsString('DUE;VALUE=DATE:20261208', $updated);
		$cleared = (string)TaskMapper::applyToVTodo($updated, new TaskFields('x'), ['due'], new \DateTimeImmutable());
		$this->assertStringNotContainsString('DUE', $cleared);
	}

	public function testAlarmsBecomeReminderMoments(): void {
		$ics = self::ics(
			"SUMMARY:x\r\nDUE:20261205T140000Z\r\n"
			. "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;RELATED=END:-PT15M\r\nEND:VALARM\r\n"
			. "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;VALUE=DATE-TIME:20261204T090000Z\r\nEND:VALARM\r\n"
		);

		$task = TaskMapper::fromVTodo(1, 'a.ics', $ics, 0);

		$this->assertSame(['2026-12-04T09:00:00Z', '2026-12-05T13:45:00Z'], $task?->fields->reminders);
	}

	public function testWritingRemindersKeepsMatchingAlarmsAsTheyAre(): void {
		$ics = self::ics(
			"SUMMARY:x\r\nDUE:20261205T140000Z\r\n"
			. "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;RELATED=END:-PT15M\r\nEND:VALARM\r\n"
			. "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;VALUE=DATE-TIME:20261204T090000Z\r\nEND:VALARM\r\n"
		);

		$updated = (string)TaskMapper::applyToVTodo($ics, new TaskFields('x', reminders: ['2026-12-05T13:45:00Z', '2026-12-05T08:00:00Z']), ['reminders'], new \DateTimeImmutable());

		$this->assertStringContainsString('TRIGGER;RELATED=END:-PT15M', $updated, 'the relative alarm stays relative');
		$this->assertStringNotContainsString('20261204T090000Z', $updated, 'the dropped reminder is gone');
		$this->assertSame(['2026-12-05T08:00:00Z', '2026-12-05T13:45:00Z'], TaskMapper::fromVTodo(1, 'a.ics', $updated, 0)?->fields->reminders);
	}

	public function testHabiticaRemindersKeepTheirIdsAndLeaveTheAppReminderOut(): void {
		$todo = ['reminders' => [
			['id' => 'r1', 'time' => '2026-12-05T13:45:00.000Z'],
			['id' => 'r2', 'time' => '2026-12-05T14:00:00.000Z'],
		]];

		$this->assertSame(['2026-12-05T13:45:00Z'], TaskMapper::todoFields($todo, appReminder: '2026-12-05T14:00:00Z')->reminders);

		$update = TaskMapper::todoUpdate(new TaskFields('x', reminders: ['2026-12-05T13:45:00Z', '2026-12-06T08:00:00Z']), ['reminders'], current: $todo, appReminder: '2026-12-05T14:00:00Z');
		$this->assertSame([
			['time' => '2026-12-05T13:45:00.000Z', 'id' => 'r1'],
			['time' => '2026-12-06T08:00:00.000Z'],
			['time' => '2026-12-05T14:00:00.000Z', 'id' => 'r2'],
		], $update['reminders']);
	}

	public function testNewVTodoCarriesTheDueDayAndReminders(): void {
		$ics = TaskMapper::newVTodo(new TaskFields('x', due: '2026-12-05', reminders: ['2026-12-05T07:00:00Z']), 'u', new \DateTimeImmutable());

		$task = TaskMapper::fromVTodo(1, 'u.ics', $ics, 0);
		$this->assertSame('2026-12-05', $task?->fields->due);
		$this->assertSame(['2026-12-05T07:00:00Z'], $task?->fields->reminders);
	}

	public function testPriorityMapsToDifficultyAndBack(): void {
		$map = new \OCA\Habitica\Sync\DifficultyMap(['3' => 'medium']);

		$this->assertSame('medium', TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:x\r\nPRIORITY:3\r\n"), 0, difficulty: $map)?->fields->difficulty);
		$this->assertSame('trivial', TaskMapper::fromVTodo(1, 'a.ics', self::ics("SUMMARY:x\r\n"), 0)?->fields->difficulty);

		$hard = (string)TaskMapper::applyToVTodo(self::ics("SUMMARY:x\r\nPRIORITY:7\r\n"), new TaskFields('x', difficulty: 'hard'), ['difficulty'], new \DateTimeImmutable());
		$this->assertStringContainsString('PRIORITY:1', $hard);
		$trivial = (string)TaskMapper::applyToVTodo($hard, new TaskFields('x', difficulty: 'trivial'), ['difficulty'], new \DateTimeImmutable());
		$this->assertStringNotContainsString('PRIORITY', $trivial);
	}

	public function testDifficultyGoesToHabiticaAsItsNumber(): void {
		$this->assertSame(['priority' => 1.5], TaskMapper::todoUpdate(new TaskFields('x', difficulty: 'medium'), ['difficulty']));
		$this->assertSame('hard', TaskMapper::todoFields(['priority' => 2])->difficulty);
	}

	public function testTodoModified(): void {
		$this->assertSame(1800000000, TaskMapper::todoModified(['updatedAt' => '2027-01-15T08:00:00.000Z']));
		$this->assertSame(0, TaskMapper::todoModified([]));
	}

	public function testHashesChangeOnlyForTheChangedField(): void {
		$before = (new TaskFields('Buy milk', 'note'))->hashes();
		$after = (new TaskFields('Buy oat milk', 'note'))->hashes();

		$this->assertNotSame($before['title'], $after['title']);
		$this->assertSame($before['notes'], $after['notes']);
	}

	private static function berlin(): \DateTimeZone {
		return new \DateTimeZone('Europe/Berlin');
	}

	/** Due at 08:00 Berlin time, repeating daily */
	private const TIMED = "SUMMARY:Stretch\r\nDTSTART;TZID=Europe/Berlin:20270115T080000\r\nDUE;TZID=Europe/Berlin:20270115T080000\r\nRRULE:FREQ=DAILY\r\n";

	public function testAlarmsBeforeADueTimeBecomeTimesOfDay(): void {
		$ics = self::ics(self::TIMED . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;RELATED=END:-PT15M\r\nEND:VALARM\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;RELATED=END:PT1H\r\nEND:VALARM\r\n");
		$task = TaskMapper::fromVTodo(7, 'task-1.ics', $ics, 0, self::berlin());

		$this->assertNotNull($task);
		$this->assertSame(['07:45', '09:00'], TaskMapper::reminderTimes($task->fields, self::berlin()));
	}

	public function testDailyRemindersAreReadAsTimesOfDay(): void {
		$daily = ['reminders' => [
			['id' => 'r1', 'time' => '2026-12-01T11:30:10.214Z'],
			['id' => 'r2', 'time' => '2027-01-15T06:45:00.000Z'],
		]];

		$this->assertSame(['r2' => '07:45', 'r1' => '12:30'], TaskMapper::dailyReminderTimes($daily, self::berlin()));
	}

	public function testDailyRemindersKeepTheIdsOfThoseThatStay(): void {
		$daily = ['reminders' => [['id' => 'r1', 'time' => '2026-12-01T06:45:00.000Z']]];

		$this->assertSame([
			['time' => '2027-01-15T06:45:00.000Z', 'id' => 'r1'],
			['time' => '2027-01-15T17:00:00.000Z'],
		], TaskMapper::dailyReminders(['07:45', '18:00'], $daily, self::berlin(), '2027-01-15'));
	}

	public function testReminderTimesBecomeAlarmsRelativeToTheDueTime(): void {
		$ics = self::ics(self::TIMED . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;RELATED=END:-PT15M\r\nEND:VALARM\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;RELATED=END:-PT1H\r\nEND:VALARM\r\n");

		$updated = TaskMapper::applyReminderTimes($ics, ['07:45', '09:30'], self::berlin(), new \DateTimeImmutable('2027-01-15T09:00:00Z'));

		$this->assertNotNull($updated);
		$this->assertStringContainsString("TRIGGER;RELATED=END:-PT15M\r\n", $updated);
		$this->assertStringNotContainsString('-PT1H', $updated);
		$this->assertStringContainsString("TRIGGER;RELATED=END:PT1H30M\r\n", $updated);
		$task = TaskMapper::fromVTodo(7, 'task-1.ics', $updated, 0, self::berlin());
		$this->assertNotNull($task);
		$this->assertSame(['07:45', '09:30'], TaskMapper::reminderTimes($task->fields, self::berlin()));
	}

	public function testATaskDueOnADateAloneTakesNoReminderTimes(): void {
		$this->assertNull(TaskMapper::applyReminderTimes(self::ics("SUMMARY:Stretch\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY\r\n"), ['07:45'], self::berlin(), new \DateTimeImmutable()));
	}
}
