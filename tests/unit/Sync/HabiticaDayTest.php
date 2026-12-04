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

	public function testNextDay(): void {
		$this->assertSame('2027-01-01', HabiticaDay::next('2026-12-31'));
		$this->assertSame('2028-02-29', HabiticaDay::next('2028-02-28'));
	}
}
