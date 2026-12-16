<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\DailyHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DailyHistoryTest extends TestCase {
	private static function entry(string $moment, float $value, bool $completed, bool $isDue = true): array {
		return ['date' => (int)strtotime($moment) * 1000, 'value' => $value, 'isDue' => $isDue, 'completed' => $completed];
	}

	public static function histories(): array {
		return [
			'scored down by the next reset' => [[
				self::entry('2026-12-08T11:00:00Z', 5, true),
				self::entry('2026-12-10T07:00:00Z', 3.5, false),
			], true],
			'left alone by the next reset' => [[
				self::entry('2026-12-08T11:00:00Z', 5, true),
				self::entry('2026-12-10T07:00:00Z', 5, false),
			], false],
			'no reset since the day' => [[
				self::entry('2026-12-08T11:00:00Z', 5, true),
			], false],
			'ticked after the reset' => [[
				self::entry('2026-12-08T11:00:00Z', 5, true),
				self::entry('2026-12-10T07:30:00Z', 5.5, true),
			], false],
			'a reset on the day itself' => [[
				self::entry('2026-12-08T11:00:00Z', 5, true),
				self::entry('2026-12-09T07:00:00Z', 3.5, false),
			], false],
			'only the first reset after the day counts' => [[
				self::entry('2026-12-08T11:00:00Z', 5, true),
				self::entry('2026-12-12T07:00:00Z', 5, false),
				self::entry('2026-12-13T07:00:00Z', 3.5, false),
			], false],
			'no entry before the reset, due' => [[
				self::entry('2026-12-10T07:00:00Z', 0, false, true),
			], true],
			'no entry before the reset, not due' => [[
				self::entry('2026-12-10T07:00:00Z', 0, false, false),
			], false],
			'entries out of order' => [[
				self::entry('2026-12-10T07:00:00Z', 3.5, false),
				self::entry('2026-12-08T11:00:00Z', 5, true),
			], true],
		];
	}

	#[DataProvider('histories')]
	public function testMissedAfter(array $history, bool $missed): void {
		$this->assertSame($missed, DailyHistory::missedAfter(['history' => $history], '2026-12-09', -120, 0));
	}

	public function testADailyWithoutHistoryWasNotMissed(): void {
		$this->assertFalse(DailyHistory::missedAfter([], '2026-12-09', -120, 0));
	}
}
