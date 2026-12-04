<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\DailySchedule;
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
}
