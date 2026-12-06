<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\DailySchedule;
use OCA\Habitica\Sync\RepeatRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Recur\RRuleIterator;

class DailyScheduleTest extends TestCase {
	/** UTC+2, as Habitica stores it (minutes behind UTC). */
	private const OFFSET = -120;

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function daily(array $overrides): array {
		return array_merge([
			'type' => 'daily',
			'frequency' => 'weekly',
			'everyX' => 1,
			// Midnight on 2026-10-01 in UTC+2
			'startDate' => '2026-09-30T22:00:00.000Z',
			'repeat' => ['m' => true, 't' => true, 'w' => true, 'th' => true, 'f' => true, 's' => true, 'su' => true],
			'daysOfMonth' => [],
			'weeksOfMonth' => [],
		], $overrides);
	}

	private static function schedule(array $overrides): DailySchedule {
		$schedule = DailySchedule::fromDaily(self::daily($overrides), self::OFFSET);
		self::assertNotNull($schedule);
		return $schedule;
	}

	/**
	 * @return list<string> Due days from $from for $days days
	 */
	private static function dueDays(DailySchedule $schedule, string $from, int $days): array {
		$due = [];
		$date = new \DateTimeImmutable($from . ' 00:00:00', new \DateTimeZone('UTC'));
		for ($i = 0; $i < $days; $i++) {
			$day = $date->modify('+' . $i . ' days')->format('Y-m-d');
			if ($schedule->isDueOn($day)) {
				$due[] = $day;
			}
		}
		return $due;
	}

	public static function schedules(): array {
		$none = ['m' => false, 't' => false, 'w' => false, 'th' => false, 'f' => false, 's' => false, 'su' => false];
		return [
			'every day' => [['frequency' => 'daily'], '2026-10-01', 4, ['2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04'], 'FREQ=DAILY;INTERVAL=1'],
			'every third day' => [['frequency' => 'daily', 'everyX' => 3], '2026-10-01', 8, ['2026-10-01', '2026-10-04', '2026-10-07'], 'FREQ=DAILY;INTERVAL=3'],
			// 2026-10-01 is a Thursday; Habitica steps weeks from the start date, so weeks start on Thursday.
			'weekdays every other week' => [
				['everyX' => 2, 'repeat' => ['m' => true, 'w' => true] + $none],
				'2026-10-01', 21,
				['2026-10-05', '2026-10-07', '2026-10-19', '2026-10-21'],
				'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;WKST=TH',
			],
			'monthly on two dates' => [
				['frequency' => 'monthly', 'daysOfMonth' => [15, 1]],
				'2026-10-01', 62,
				['2026-10-01', '2026-10-15', '2026-11-01', '2026-11-15', '2026-12-01'],
				'FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=1,15',
			],
			'every other month on the 31st' => [
				['frequency' => 'monthly', 'everyX' => 2, 'daysOfMonth' => [31]],
				'2026-10-01', 160,
				['2026-10-31', '2026-12-31'],
				'FREQ=MONTHLY;INTERVAL=2;BYMONTHDAY=31',
			],
			'second and fourth Tuesday' => [
				['frequency' => 'monthly', 'weeksOfMonth' => [3, 1], 'repeat' => ['t' => true] + $none],
				'2026-10-01', 61,
				['2026-10-13', '2026-10-27', '2026-11-10', '2026-11-24'],
				'FREQ=MONTHLY;INTERVAL=1;BYDAY=2TU,4TU',
			],
			'yearly' => [['frequency' => 'yearly'], '2026-10-01', 800, ['2026-10-01', '2027-10-01', '2028-10-01'], 'FREQ=YEARLY;INTERVAL=1'],
		];
	}

	#[DataProvider('schedules')]
	public function testDueDaysAndRepeatRule(array $overrides, string $from, int $days, array $expected, string $rule): void {
		$schedule = self::schedule($overrides);

		$this->assertSame($expected, self::dueDays($schedule, $from, $days));
		$this->assertSame($rule, $schedule->repeatRule());
	}

	/**
	 * The repeat rule, anchored on a due day, gives exactly the days Habitica treats as due.
	 */
	#[DataProvider('schedules')]
	public function testRepeatRuleMatchesHabiticasDueDays(array $overrides): void {
		$schedule = self::schedule($overrides);
		$first = $schedule->dueOnOrAfter('2026-10-01');
		$this->assertNotNull($first);

		$end = (new \DateTimeImmutable($first . ' 00:00:00', new \DateTimeZone('UTC')))->modify('+800 days');
		$fromRule = [];
		$iterator = new RRuleIterator($schedule->repeatRule(), new \DateTimeImmutable($first . ' 00:00:00', new \DateTimeZone('UTC')));
		while ($iterator->valid() && $iterator->current() < $end) {
			$fromRule[] = $iterator->current()->format('Y-m-d');
			$iterator->next();
		}

		$this->assertSame(self::dueDays($schedule, $first, 800), $fromRule);
	}

	public function testReadsTheStartDateInTheUsersTimeZone(): void {
		// 22:00 UTC on 30 September is already 1 October in UTC+2.
		$schedule = self::schedule(['frequency' => 'monthly', 'daysOfMonth' => [1]]);

		$this->assertFalse($schedule->isDueOn('2026-09-30'));
		$this->assertTrue($schedule->isDueOn('2026-10-01'));
	}

	public function testNothingIsDueBeforeTheStart(): void {
		$schedule = self::schedule(['frequency' => 'daily']);

		$this->assertFalse($schedule->isDueOn('2026-09-30'));
		$this->assertSame('2026-10-01', $schedule->dueOnOrAfter('2026-08-01'));
	}

	public function testNextDueDay(): void {
		$therapy = self::schedule(['repeat' => ['m' => false, 't' => false, 'w' => false, 'th' => true, 'f' => false, 's' => false, 'su' => false]]);

		$this->assertSame('2026-12-10', $therapy->dueOnOrAfter('2026-12-05'));
		$this->assertSame('2026-12-10', $therapy->dueOnOrAfter('2026-12-10'));
	}

	public static function neverDue(): array {
		$none = ['m' => false, 't' => false, 'w' => false, 'th' => false, 'f' => false, 's' => false, 'su' => false];
		return [
			'weekly with no days' => [['repeat' => $none]],
			'monthly by week with no days' => [['frequency' => 'monthly', 'weeksOfMonth' => [0], 'repeat' => $none]],
			'monthly with no dates' => [['frequency' => 'monthly']],
			'no start date' => [['startDate' => null]],
			'unknown frequency' => [['frequency' => 'hourly']],
			'zero interval' => [['everyX' => 0]],
		];
	}

	#[DataProvider('neverDue')]
	public function testDailiesThatAreNeverDueHaveNoSchedule(array $overrides): void {
		$this->assertNull(DailySchedule::fromDaily(self::daily($overrides), self::OFFSET));
	}

	/**
	 * @return list<string> The rule's occurrences from $start for $days days
	 */
	private static function occurrences(string $rule, string $start, int $days): array {
		$from = new \DateTimeImmutable($start . ' 00:00:00', new \DateTimeZone('UTC'));
		$end = $from->modify('+' . $days . ' days');
		$found = [];
		$iterator = new RRuleIterator($rule, $from);
		while ($iterator->valid() && $iterator->current() < $end) {
			$found[] = $iterator->current()->format('Y-m-d');
			$iterator->next();
		}
		return $found;
	}

	public static function exactRules(): array {
		// 2026-10-07 is a Wednesday.
		return [
			'every day' => ['FREQ=DAILY'],
			'every third day' => ['FREQ=DAILY;INTERVAL=3'],
			'weekdays written as a daily rule' => ['FREQ=DAILY;BYDAY=MO,TU,WE,TH,FR'],
			'weekly on its start day' => ['FREQ=WEEKLY'],
			'every other week on two days' => ['FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE'],
			'every other week, weeks starting on Sunday' => ['FREQ=WEEKLY;INTERVAL=2;BYDAY=SU,WE,TH;WKST=SU'],
			'monthly on its start date' => ['FREQ=MONTHLY'],
			'monthly on two dates' => ['FREQ=MONTHLY;BYMONTHDAY=1,20'],
			'every third month' => ['FREQ=MONTHLY;INTERVAL=3;BYMONTHDAY=7'],
			'first and third Monday' => ['FREQ=MONTHLY;BYDAY=1MO,3MO'],
			'fifth Friday' => ['FREQ=MONTHLY;BYDAY=5FR'],
			'every Tuesday of the month' => ['FREQ=MONTHLY;BYDAY=TU'],
			'yearly' => ['FREQ=YEARLY'],
			'every other year' => ['FREQ=YEARLY;INTERVAL=2'],
			'a time of day changes nothing' => ['FREQ=DAILY;BYHOUR=9;BYMINUTE=30'],
		];
	}

	#[DataProvider('exactRules')]
	public function testARuleHabiticaCanExpressGetsTheSameDays(string $rule): void {
		$converted = DailySchedule::fromRule(new RepeatRule($rule, '2026-10-07'));

		$this->assertNotNull($converted);
		$this->assertFalse($converted['approximate']);
		// A start the rule doesn't pick still counts as its first occurrence, so compare from the day after.
		$fromRule = array_values(array_filter(self::occurrences($rule, '2026-10-07', 800), fn (string $day): bool => $day !== '2026-10-07'));
		$this->assertSame($fromRule, self::dueDays($converted['schedule'], '2026-10-08', 799));
	}

	public static function approximateRules(): array {
		$none = ['m' => false, 't' => false, 'w' => false, 'th' => false, 'f' => false, 's' => false, 'su' => false];
		return [
			'last Friday' => ['FREQ=MONTHLY;BYDAY=-1FR', ['frequency' => 'monthly', 'weeksOfMonth' => [3], 'repeat' => ['f' => true] + $none]],
			'last day of the month' => ['FREQ=MONTHLY;BYMONTHDAY=-1', ['frequency' => 'monthly', 'daysOfMonth' => [31]]],
			'only in summer' => ['FREQ=DAILY;BYMONTH=6,7,8', ['frequency' => 'daily']],
			'hourly' => ['FREQ=HOURLY;INTERVAL=4', ['frequency' => 'daily']],
			'ends after ten times' => ['FREQ=DAILY;COUNT=10', ['frequency' => 'daily']],
			'ends on a date' => ['FREQ=WEEKLY;UNTIL=20270101T000000Z', ['frequency' => 'weekly', 'repeat' => ['w' => true] + $none]],
			'first Monday and third Tuesday' => ['FREQ=MONTHLY;BYDAY=1MO,3TU', ['frequency' => 'monthly', 'weeksOfMonth' => [0, 2], 'repeat' => ['m' => true, 't' => true] + $none]],
			'yearly on other days' => ['FREQ=YEARLY;BYMONTH=3;BYMONTHDAY=1', ['frequency' => 'yearly']],
			'the second-to-last weekday of the month' => ['FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-2', ['frequency' => 'monthly', 'weeksOfMonth' => [0, 1, 2, 3, 4], 'repeat' => ['m' => true, 't' => true, 'w' => true, 'th' => true, 'f' => true, 's' => false, 'su' => false]]],
		];
	}

	#[DataProvider('approximateRules')]
	public function testARuleHabiticaCannotExpressGetsTheNearestSchedule(string $rule, array $nearest): void {
		$converted = DailySchedule::fromRule(new RepeatRule($rule, '2026-10-07'));

		$this->assertNotNull($converted);
		$this->assertTrue($converted['approximate']);
		$expected = DailySchedule::fromDaily(self::daily(['startDate' => '2026-10-06T22:00:00.000Z'] + $nearest), self::OFFSET);
		$this->assertNotNull($expected);
		$this->assertSame($expected->fingerprint(), $converted['schedule']->fingerprint());
	}

	public function testATaskDueLaterThanItStartsIsApproximate(): void {
		$converted = DailySchedule::fromRule(new RepeatRule('FREQ=WEEKLY', '2026-10-07', true));

		$this->assertNotNull($converted);
		$this->assertTrue($converted['approximate']);
	}

	public function testAnUnreadableRuleHasNoSchedule(): void {
		$this->assertNull(DailySchedule::fromRule(new RepeatRule('INTERVAL=2', '2026-10-07')));
		$this->assertNull(DailySchedule::fromRule(new RepeatRule('FREQ=DAILY', 'someday')));
	}

	/**
	 * A Daily turned into a rule and back is the same Schedule, wherever the series has got to.
	 */
	#[DataProvider('schedules')]
	public function testARuleWrittenForADailyReadsBackAsTheSameSchedule(array $overrides): void {
		$schedule = self::schedule($overrides);

		foreach (['2026-10-01', '2027-02-11', '2028-06-30'] as $from) {
			$day = $schedule->dueOnOrAfter($from);
			$this->assertNotNull($day);
			$converted = DailySchedule::fromRule(new RepeatRule($schedule->repeatRule(), $day));
			$this->assertNotNull($converted);
			$this->assertFalse($converted['approximate']);
			$this->assertSame($schedule->fingerprint(), $converted['schedule']->fingerprint(), $from);
		}
	}

	#[DataProvider('schedules')]
	public function testTheDailyFieldsReadBackAsTheSameSchedule(array $overrides): void {
		$schedule = self::schedule($overrides);

		$read = DailySchedule::fromDaily(self::daily($schedule->toDaily(self::OFFSET)), self::OFFSET);

		$this->assertNotNull($read);
		$this->assertSame($schedule->fingerprint(), $read->fingerprint());
		$this->assertSame(self::dueDays($schedule, '2026-09-01', 400), self::dueDays($read, '2026-09-01', 400));
	}

	public function testSchedulesDueOnOtherDaysDiffer(): void {
		$this->assertNotSame(
			self::schedule(['frequency' => 'daily', 'everyX' => 2])->fingerprint(),
			self::schedule(['frequency' => 'daily', 'everyX' => 2, 'startDate' => '2026-10-01T22:00:00.000Z'])->fingerprint(),
		);
		$this->assertNotSame(self::schedule([])->fingerprint(), self::schedule(['frequency' => 'daily'])->fingerprint());
	}
}
