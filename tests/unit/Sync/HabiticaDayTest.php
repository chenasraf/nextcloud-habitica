<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\HabiticaDay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HabiticaDayTest extends TestCase {
	public static function moments(): array {
		return [
			'afternoon in UTC+2' => ['2026-12-05T13:00:00Z', -120, 0, '2026-12-05'],
			'just after local midnight in UTC+2' => ['2026-12-04T22:30:00Z', -120, 0, '2026-12-05'],
			'before a 04:00 day start' => ['2026-12-05T01:00:00Z', -120, 4, '2026-12-04'],
			'after a 04:00 day start' => ['2026-12-05T02:30:00Z', -120, 4, '2026-12-05'],
			'evening in UTC-5' => ['2026-12-06T02:00:00Z', 300, 0, '2026-12-05'],
		];
	}

	#[DataProvider('moments')]
	public function testDayAt(string $moment, int $timezoneOffset, int $dayStart, string $day): void {
		$this->assertSame($day, HabiticaDay::at((int)strtotime($moment), $timezoneOffset, $dayStart));
	}

	public static function resets(): array {
		return [
			'reset ran this morning' => ['2026-12-05T18:00:00Z', '2026-12-05T07:00:00Z', -120, 0, '2026-12-05'],
			'reset still pending from yesterday' => ['2026-12-05T18:00:00Z', '2026-12-04T07:00:00Z', -120, 0, '2026-12-04'],
			'reset pending for days' => ['2026-12-05T18:00:00Z', '2026-12-01T19:00:00Z', -120, 0, '2026-12-01'],
			'reset after midnight, before a 04:00 day start' => ['2026-12-05T18:00:00Z', '2026-12-04T23:30:00Z', -120, 4, '2026-12-04'],
			'reset in UTC-5 the evening before, in UTC' => ['2026-12-05T18:00:00Z', '2026-12-05T03:00:00Z', 300, 0, '2026-12-04'],
			'a reset time ahead of the clock counts as now' => ['2026-12-05T18:00:00Z', '2026-12-07T07:00:00Z', -120, 0, '2026-12-05'],
			'no reset known' => ['2026-12-05T18:00:00Z', null, -120, 0, '2026-12-05'],
		];
	}

	#[DataProvider('resets')]
	public function testTicksCountForTheDayOfTheLastReset(string $now, ?string $lastReset, int $timezoneOffset, int $dayStart, string $day): void {
		$this->assertSame($day, HabiticaDay::current((int)strtotime($now), $lastReset !== null ? (int)strtotime($lastReset) : null, $timezoneOffset, $dayStart));
	}

	public function testNextDay(): void {
		$this->assertSame('2027-01-01', HabiticaDay::next('2026-12-31'));
		$this->assertSame('2028-02-29', HabiticaDay::next('2028-02-28'));
	}

	public function testPreviousDay(): void {
		$this->assertSame('2026-12-31', HabiticaDay::previous('2027-01-01'));
		$this->assertSame('2028-02-29', HabiticaDay::previous('2028-03-01'));
	}
}
