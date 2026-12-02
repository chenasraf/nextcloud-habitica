<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Sync\FirstSyncPlanner;
use OCA\Habitica\Sync\TaskFields;
use OCA\Habitica\Sync\TaskMapper;
use OCA\Habitica\Tasks\NextcloudTask;
use PHPUnit\Framework\TestCase;

class FirstSyncPlannerTest extends TestCase {
	private static function list(int $calendarId, string $tagId, bool $default = false, bool $pending = true): SyncedList {
		$list = new SyncedList();
		$list->setCalendarId($calendarId);
		$list->setListTagId($tagId);
		$list->setIsDefault($default);
		$list->setFirstSyncedAt($pending ? null : 1);
		return $list;
	}

	private static function task(int $calendarId, string $title, int $modified = 0, bool $completed = false, ?string $parent = null): NextcloudTask {
		return new NextcloudTask($calendarId, strtolower(str_replace(' ', '-', $title)) . "-$modified.ics", "uid-$title-$modified", new TaskFields($title), $completed, false, $parent, $modified);
	}

	/**
	 * @param list<string> $tags
	 * @return array<string, mixed>
	 */
	private static function todo(string $text, array $tags = [], string $created = '2026-01-01T00:00:00.000Z'): array {
		return ['text' => $text, 'tags' => $tags, 'createdAt' => $created];
	}

	/**
	 * @return array{matched: list<string>, toHabitica: list<string>, toNextcloud: list<string>}
	 */
	private static function summary(\OCA\Habitica\Sync\FirstSyncPlan $plan): array {
		return [
			'matched' => array_map(fn (array $m) => $m['task']->fields->title . '=' . $m['todoId'], $plan->matches),
			'toHabitica' => array_map(fn (NextcloudTask $t) => $t->fields->title, $plan->toHabitica),
			'toNextcloud' => array_map(fn (array $i) => $i['todo']['text'] . '@' . $i['list']->getCalendarId(), $plan->toNextcloud),
		];
	}

	public function testMatchesByTitleAndCreatesTheRest(): void {
		$lists = [self::list(1, 'tag-1', default: true)];

		$plan = FirstSyncPlanner::plan($lists, [
			self::task(1, 'Buy milk'),
			self::task(1, 'Call mum'),
		], [
			'h1' => self::todo('Buy milk'),
			'h2' => self::todo('Water plants'),
		]);

		$this->assertSame([
			'matched' => ['Buy milk=h1'],
			'toHabitica' => ['Call mum'],
			'toNextcloud' => ['Water plants@1'],
		], self::summary($plan));
	}

	public function testDuplicateTitlesPairOldestFirst(): void {
		$lists = [self::list(1, 'tag-1', default: true)];

		$plan = FirstSyncPlanner::plan($lists, [
			self::task(1, 'Laundry', modified: 200),
			self::task(1, 'Laundry', modified: 100),
			self::task(1, 'Laundry', modified: 300),
		], [
			'newer' => self::todo('Laundry', created: '2026-03-01T00:00:00.000Z'),
			'older' => self::todo('Laundry', created: '2026-02-01T00:00:00.000Z'),
		]);

		$this->assertSame(['Laundry=older', 'Laundry=newer'], self::summary($plan)['matched']);
		$this->assertSame(300, $plan->toHabitica[0]->lastModified, 'the newest unmatched task gets its own To-Do');
		$this->assertSame(100, $plan->matches[0]['task']->lastModified);
	}

	public function testCompletedSubtasksAndUntitledTasksAreLeftOut(): void {
		$lists = [self::list(1, 'tag-1', default: true)];

		$plan = FirstSyncPlanner::plan($lists, [
			self::task(1, 'Done', completed: true),
			self::task(1, 'Child', parent: 'p'),
			self::task(1, ''),
		], []);

		$this->assertSame(['matched' => [], 'toHabitica' => [], 'toNextcloud' => []], self::summary($plan));
	}

	public function testOnlyPendingListsArePlanned(): void {
		$lists = [
			self::list(1, 'tag-1', default: true, pending: false),
			self::list(2, 'tag-2'),
		];

		$plan = FirstSyncPlanner::plan($lists, [
			self::task(1, 'In a synced list'),
			self::task(2, 'In the new list'),
		], [
			'h1' => self::todo('Untagged'),
			'h2' => self::todo('Tagged for the new list', ['tag-2']),
		]);

		$this->assertSame([
			'matched' => [],
			'toHabitica' => ['In the new list'],
			'toNextcloud' => ['Tagged for the new list@2'],
		], self::summary($plan), 'untagged To-Dos belong to the Default List, which already syncs');
	}

	public function testTodosOnlyMatchTasksInTheirOwnScope(): void {
		$lists = [
			self::list(1, 'tag-1', default: true, pending: false),
			self::list(2, 'tag-2'),
		];

		$plan = FirstSyncPlanner::plan($lists, [self::task(2, 'Report')], ['h1' => self::todo('Report')]);

		$this->assertSame([], $plan->matches, 'an untagged To-Do belongs to the Default List, not the new list');
		$this->assertCount(1, $plan->toHabitica);
	}

	public function testOwnTodosAreNotImported(): void {
		$lists = [self::list(1, 'tag-1', default: true)];

		$plan = FirstSyncPlanner::plan($lists, [], [
			'h1' => ['text' => 'Created for a task', 'alias' => TaskMapper::alias('x'), 'tags' => []],
		]);

		$this->assertSame([], $plan->toNextcloud);
	}

	public function testNothingIsPendingNothingIsPlanned(): void {
		$lists = [self::list(1, 'tag-1', default: true, pending: false)];

		$plan = FirstSyncPlanner::plan($lists, [self::task(1, 'x')], ['h1' => self::todo('y')]);

		$this->assertSame(['matched' => [], 'toHabitica' => [], 'toNextcloud' => []], self::summary($plan));
	}
}
