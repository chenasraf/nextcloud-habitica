<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Sync\DailyPlan;
use OCA\Habitica\Sync\DailyPlanner;
use OCA\Habitica\Sync\RepeatRule;
use OCA\Habitica\Sync\TaskFields;
use OCA\Habitica\Sync\TaskMapper;
use OCA\Habitica\Tasks\NextcloudTask;
use PHPUnit\Framework\TestCase;

class DailyPlannerTest extends TestCase {
	private static function list(int $calendarId, string $tagId, bool $default = false, bool $active = true): SyncedList {
		$list = new SyncedList();
		$list->setCalendarId($calendarId);
		$list->setListTagId($tagId);
		$list->setIsDefault($default);
		$list->setFirstSyncedAt($active ? 1 : null);
		return $list;
	}

	private static function task(int $calendarId, string $title, bool $recurring = true, int $modified = 0, bool $completed = false, ?string $parent = null, string $rule = 'FREQ=DAILY'): NextcloudTask {
		return new NextcloudTask($calendarId, strtolower(str_replace(' ', '-', $title)) . "-$modified.ics", "uid-$title-$modified", new TaskFields($title), $completed, false, $parent, $modified, null, $recurring, $recurring ? new RepeatRule($rule, '2026-10-01') : null);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function daily(string $id, string $text, array $overrides = []): array {
		return array_merge([
			'id' => $id,
			'type' => 'daily',
			'text' => $text,
			'tags' => [],
			'frequency' => 'daily',
			'everyX' => 1,
			'startDate' => '2026-09-30T22:00:00.000Z',
			'repeat' => [],
			'createdAt' => '2026-01-01T00:00:00.000Z',
		], $overrides);
	}

	/**
	 * @param list<array<string, mixed>> $dailies
	 */
	private static function plan(array $lists, array $tasks, array $dailies): DailyPlan {
		$byId = [];
		foreach ($dailies as $daily) {
			$byId[$daily['id']] = $daily;
		}
		return DailyPlanner::plan($lists, $tasks, $byId, -120);
	}

	/**
	 * @return array{matched: list<string>, toNextcloud: list<string>, neverDue: list<string>}
	 */
	private static function summary(DailyPlan $plan): array {
		return [
			'matched' => array_map(fn (array $m) => $m['task']->fields->title . '=' . $m['dailyId'], $plan->matches),
			'toNextcloud' => array_map(fn (array $i) => $i['daily']['text'] . '@' . $i['list']->getCalendarId(), $plan->toNextcloud),
			'neverDue' => array_map(fn (array $d) => (string)$d['text'], $plan->neverDue),
		];
	}

	public function testLinksSameTitledRecurringTasksAndCreatesTheRest(): void {
		$plan = self::plan([self::list(1, 'tag-1', default: true)], [
			self::task(1, 'Meditate'),
		], [
			self::daily('d1', 'Meditate'),
			self::daily('d2', 'Stretch'),
		]);

		$this->assertSame(['matched' => ['Meditate=d1'], 'toNextcloud' => ['Stretch@1'], 'neverDue' => []], self::summary($plan));
	}

	public function testOnlyOpenTopLevelRecurringTasksAreMatched(): void {
		$plan = self::plan([self::list(1, 'tag-1', default: true)], [
			self::task(1, 'Meditate', recurring: false),
			self::task(1, 'Stretch', completed: true),
			self::task(1, 'Walk', parent: 'uid-parent'),
		], [
			self::daily('d1', 'Meditate'),
			self::daily('d2', 'Stretch'),
			self::daily('d3', 'Walk'),
		]);

		$this->assertSame([], $plan->matches);
		$this->assertCount(3, $plan->toNextcloud);
	}

	public function testPlacesDailiesByListTagOrInTheDefaultList(): void {
		$plan = self::plan([self::list(1, 'tag-1', default: true), self::list(2, 'tag-2')], [], [
			self::daily('d1', 'Meditate', ['tags' => ['tag-2', 'other']]),
			self::daily('d2', 'Stretch'),
		]);

		$this->assertSame(['Meditate@2', 'Stretch@1'], self::summary($plan)['toNextcloud']);
	}

	public function testWaitsForAListStillAwaitingItsFirstSync(): void {
		$plan = self::plan([self::list(1, 'tag-1', default: true), self::list(2, 'tag-2', active: false)], [
			self::task(2, 'Stretch'),
		], [
			self::daily('d1', 'Meditate', ['tags' => ['tag-2']]),
			self::daily('d2', 'Stretch'),
		]);

		$this->assertSame(['matched' => [], 'toNextcloud' => ['Stretch@1'], 'neverDue' => []], self::summary($plan));
	}

	public function testNeverDueDailiesGetNoTask(): void {
		$plan = self::plan([self::list(1, 'tag-1', default: true)], [self::task(1, 'Off')], [
			self::daily('d1', 'Off', ['frequency' => 'weekly', 'repeat' => ['m' => false]]),
		]);

		$this->assertSame(['matched' => [], 'toNextcloud' => [], 'neverDue' => ['Off']], self::summary($plan));
	}

	public function testLeavesOutDailiesTheAppCreated(): void {
		$plan = self::plan([self::list(1, 'tag-1', default: true)], [], [
			self::daily('d1', 'Meditate', ['alias' => TaskMapper::alias('some-task')]),
		]);

		$this->assertSame([], $plan->toNextcloud);
	}

	public function testEachTaskAndDailyIsUsedOnce(): void {
		$plan = self::plan([self::list(1, 'tag-1', default: true)], [
			self::task(1, 'Meditate', modified: 1),
			self::task(1, 'Meditate', modified: 2),
		], [
			self::daily('d1', 'Meditate', ['createdAt' => '2026-02-01T00:00:00.000Z']),
			self::daily('d2', 'Meditate', ['createdAt' => '2026-01-01T00:00:00.000Z']),
			self::daily('d3', 'Meditate', ['createdAt' => '2026-03-01T00:00:00.000Z']),
		]);

		$this->assertSame(['matched' => ['Meditate=d2', 'Meditate=d1'], 'toNextcloud' => ['Meditate@1'], 'neverDue' => []], self::summary($plan));
	}

	public function testRecurringTasksWithoutADailyGetOne(): void {
		$plan = self::plan([self::list(1, 'tag-1', default: true), self::list(2, 'tag-2', active: false)], [
			self::task(1, 'Meditate'),
			self::task(1, 'Physio', rule: 'FREQ=WEEKLY;BYDAY=MO,TH'),
			self::task(1, 'Pay rent', rule: 'FREQ=MONTHLY;BYDAY=-1FR'),
			self::task(1, 'Buy milk', recurring: false),
			self::task(1, 'Done', completed: true),
			self::task(2, 'Not synced yet'),
		], [self::daily('d1', 'Meditate')]);

		$this->assertSame(['Meditate=d1'], self::summary($plan)['matched']);
		$this->assertEquals(
			['Physio' => false, 'Pay rent' => true],
			array_combine(
				array_map(fn (array $t) => $t['task']->fields->title, $plan->toHabitica),
				array_map(fn (array $t) => $t['approximate'], $plan->toHabitica),
			),
		);
		$this->assertSame(['monthly', 'weekly'], array_map(fn (array $t) => $t['schedule']->frequency, $plan->toHabitica));
	}

	public function testATaskGoesBackToTheDailyTheAppMadeForIt(): void {
		$task = self::task(1, 'Physio');
		$plan = self::plan([self::list(1, 'tag-1', default: true)], [$task], [
			self::daily('d1', 'Physio (renamed)', ['alias' => TaskMapper::alias($task->uid)]),
			self::daily('d2', 'Physio'),
		]);

		$this->assertSame(['matched' => ['Physio=d1'], 'toNextcloud' => ['Physio@1'], 'neverDue' => []], self::summary($plan));
		$this->assertSame([], $plan->toHabitica);
	}

	private static function link(NextcloudTask $task, string $habiticaId, string $type): Link {
		$link = new Link();
		$link->setCalendarId($task->calendarId);
		$link->setObjectUri($task->objectUri);
		$link->setHabiticaId($habiticaId);
		$link->setHabiticaType($type);
		return $link;
	}

	public function testATaskThatGainedARepeatRuleSwapsItsOpenToDoForADaily(): void {
		$repeats = self::task(1, 'Water plants', rule: 'FREQ=WEEKLY;BYDAY=SA');
		$completedTodo = self::task(1, 'Old chore');
		$oneOff = self::task(1, 'Buy milk', recurring: false);

		$replacements = DailyPlanner::replacements(
			[self::link($repeats, 't1', Link::TYPE_TODO), self::link($completedTodo, 't2', Link::TYPE_TODO), self::link($oneOff, 't3', Link::TYPE_TODO)],
			[],
			[$repeats, $completedTodo, $oneOff],
			['t1' => [], 't3' => []],
		);

		$this->assertSame(['t1'], array_map(fn (array $r) => $r['link']->getHabiticaId(), $replacements['toDaily']));
		$this->assertSame('weekly', $replacements['toDaily'][0]['schedule']->frequency);
		$this->assertSame([], $replacements['toTodo']);
	}

	public function testATaskThatLostItsRepeatRuleSwapsItsDailyForAToDo(): void {
		$oneOff = self::task(1, 'Call mum', recurring: false);
		$repeats = self::task(1, 'Stretch');
		$done = self::task(1, 'Finished', recurring: false, completed: true);

		$replacements = DailyPlanner::replacements([], [
			'd1' => self::link($oneOff, 'd1', Link::TYPE_DAILY),
			'd2' => self::link($repeats, 'd2', Link::TYPE_DAILY),
			'd3' => self::link($done, 'd3', Link::TYPE_DAILY),
		], [$oneOff, $repeats, $done], []);

		$this->assertSame(['d1'], array_map(fn (array $r) => $r['link']->getHabiticaId(), $replacements['toTodo']));
		$this->assertSame([], $replacements['toDaily']);
	}

	public function testAPreviewTakesEveryToDoForOpen(): void {
		$repeats = self::task(1, 'Water plants');

		$replacements = DailyPlanner::replacements([self::link($repeats, 't1', Link::TYPE_TODO)], [], [$repeats], null);

		$this->assertCount(1, $replacements['toDaily']);
	}
}
