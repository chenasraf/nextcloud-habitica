<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\Occurrences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OccurrencesTest extends TestCase {
	private static function ics(string $todoBody): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VTODO\r\n"
			. "UID:task-1\r\nDTSTAMP:20261202T100000Z\r\nSUMMARY:Stretch\r\n" . $todoBody
			. "END:VTODO\r\nEND:VCALENDAR\r\n";
	}

	private static function tz(): \DateTimeZone {
		return new \DateTimeZone('Europe/Berlin');
	}

	private static function now(): \DateTimeImmutable {
		return new \DateTimeImmutable('2026-12-10T09:00:00Z');
	}

	public static function rules(): array {
		return [
			'every day' => ["DTSTART;VALUE=DATE:20261201\r\nDUE;VALUE=DATE:20261201\r\nRRULE:FREQ=DAILY\r\n", '2026-12-10', '2026-12-11'],
			'every other day, counted from the start' => ["DTSTART;VALUE=DATE:20261201\r\nDUE;VALUE=DATE:20261209\r\nRRULE:FREQ=DAILY;INTERVAL=2\r\n", '2026-12-10', '2026-12-11'],
			'weekdays, over a weekend' => ["DTSTART;VALUE=DATE:20261211\r\nDUE;VALUE=DATE:20261211\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR\r\n", '2026-12-11', '2026-12-14'],
			'monthly on the 15th' => ["DTSTART;VALUE=DATE:20261215\r\nDUE;VALUE=DATE:20261215\r\nRRULE:FREQ=MONTHLY;BYMONTHDAY=15\r\n", '2026-12-15', '2027-01-15'],
			'second Tuesday of the month' => ["DTSTART;VALUE=DATE:20261208\r\nDUE;VALUE=DATE:20261208\r\nRRULE:FREQ=MONTHLY;BYDAY=2TU\r\n", '2026-12-08', '2027-01-12'],
			'missed days are skipped' => ["DTSTART;VALUE=DATE:20261201\r\nDUE;VALUE=DATE:20261205\r\nRRULE:FREQ=DAILY\r\n", '2026-12-10', '2026-12-11'],
			'a start long ago' => ["DTSTART;VALUE=DATE:19900101\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY\r\n", '2026-12-10', '2026-12-11'],
		];
	}

	#[DataProvider('rules')]
	public function testMovesToTheFirstOccurrenceAfterTheDay(string $body, string $after, string $to): void {
		$moved = Occurrences::moveForward(self::ics($body), $after, self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertSame($to, $moved['to']);
		$this->assertSame($to, Occurrences::currentDay($moved['ics'], self::tz()));
	}

	public function testKeepsTheGapBetweenStartAndDue(): void {
		$moved = Occurrences::moveForward(self::ics("DTSTART;VALUE=DATE:20261207\r\nDUE;VALUE=DATE:20261209\r\nRRULE:FREQ=WEEKLY\r\n"), '2026-12-09', self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertSame(['2026-12-09', '2026-12-16'], [$moved['from'], $moved['to']]);
		$this->assertStringContainsString("DTSTART;VALUE=DATE:20261214\r\n", $moved['ics']);
		$this->assertStringContainsString("DUE;VALUE=DATE:20261216\r\n", $moved['ics']);
	}

	public function testKeepsTheTimeOfDayAndTimeZone(): void {
		$body = "DTSTART;TZID=Europe/Berlin:20261210T080000\r\nDUE;TZID=Europe/Berlin:20261210T090000\r\nRRULE:FREQ=DAILY\r\n";

		$moved = Occurrences::moveForward(self::ics($body), '2026-12-10', self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertStringContainsString("DTSTART;TZID=Europe/Berlin:20261211T080000\r\n", $moved['ics']);
		$this->assertStringContainsString("DUE;TZID=Europe/Berlin:20261211T090000\r\n", $moved['ics']);
	}

	public function testKeepsTheTimeOfDayAcrossADaylightSavingChange(): void {
		$body = "DTSTART;TZID=Europe/Berlin:20270327T090000\r\nDUE;TZID=Europe/Berlin:20270327T090000\r\nRRULE:FREQ=DAILY\r\n";

		$moved = Occurrences::moveForward(self::ics($body), '2027-03-27', self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertStringContainsString("DUE;TZID=Europe/Berlin:20270328T090000\r\n", $moved['ics']);
	}

	public function testATaskDueInUtcLateInTheEveningCountsTheLocalDay(): void {
		// 23:30 UTC on the 10th is the 11th in Berlin.
		$body = "DTSTART:20261210T233000Z\r\nDUE:20261210T233000Z\r\nRRULE:FREQ=DAILY\r\n";

		$this->assertSame('2026-12-11', Occurrences::currentDay(self::ics($body), self::tz()));
		$moved = Occurrences::moveForward(self::ics($body), '2026-12-11', self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertStringContainsString("DUE:20261211T233000Z\r\n", $moved['ics']);
	}

	public function testReopensATaskAClientMarkedCompleted(): void {
		$body = "DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY\r\nSTATUS:COMPLETED\r\nCOMPLETED:20261210T080000Z\r\nPERCENT-COMPLETE:100\r\n";

		$moved = Occurrences::moveForward(self::ics($body), '2026-12-10', self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertStringContainsString("STATUS:NEEDS-ACTION\r\n", $moved['ics']);
		$this->assertStringNotContainsString('COMPLETED:', $moved['ics']);
		$this->assertStringNotContainsString('PERCENT-COMPLETE', $moved['ics']);
		$this->assertStringContainsString("RRULE:FREQ=DAILY\r\n", $moved['ics']);
	}

	public function testATaskWithoutADueRepeatsFromItsStart(): void {
		$moved = Occurrences::moveForward(self::ics("DTSTART;VALUE=DATE:20261210\r\nRRULE:FREQ=WEEKLY\r\n"), '2026-12-10', self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertStringContainsString("DTSTART;VALUE=DATE:20261217\r\n", $moved['ics']);
		$this->assertStringNotContainsString('DUE', $moved['ics']);
	}

	public function testAnEndedSeriesHasNothingToMoveTo(): void {
		$body = "DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY;UNTIL=20261210\r\n";

		$this->assertNull(Occurrences::moveForward(self::ics($body), '2026-12-10', self::tz(), self::now()));
	}

	public function testATaskThatDoesNotRepeatIsLeftAlone(): void {
		$this->assertNull(Occurrences::moveForward(self::ics("DUE;VALUE=DATE:20261210\r\n"), '2026-12-10', self::tz(), self::now()));
	}

	public function testMovesBackToAnEarlierDay(): void {
		$moved = Occurrences::moveForward(self::ics("DTSTART;VALUE=DATE:20261207\r\nDUE;VALUE=DATE:20261209\r\nRRULE:FREQ=WEEKLY\r\n"), '2026-12-09', self::tz(), self::now());
		$this->assertNotNull($moved);

		$back = Occurrences::moveTo($moved['ics'], '2026-12-09', self::tz(), self::now());

		$this->assertNotNull($back);
		$this->assertStringContainsString("DTSTART;VALUE=DATE:20261207\r\n", $back);
		$this->assertStringContainsString("DUE;VALUE=DATE:20261209\r\n", $back);
	}
}
