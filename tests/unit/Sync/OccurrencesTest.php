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

	private static function calendar(string ...$todos): string {
		$body = '';
		foreach ($todos as $todo) {
			$body .= "BEGIN:VTODO\r\nUID:task-1\r\nDTSTAMP:20261202T100000Z\r\nSUMMARY:Stretch\r\n" . $todo . "END:VTODO\r\n";
		}
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\n" . $body . "END:VCALENDAR\r\n";
	}

	private const MASTER = "DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY\r\n";

	public static function writeStyles(): array {
		$before = ['current' => '2026-12-10', 'override' => null, 'done' => false];
		return [
			'untouched' => [$before, self::calendar(self::MASTER), null],
			'moved forward one occurrence (Nextcloud Tasks, tasks.org)' => [$before, self::calendar("DTSTART;VALUE=DATE:20261211\r\nDUE;VALUE=DATE:20261211\r\nRRULE:FREQ=DAILY\r\n"), '2026-12-10'],
			'moved forward several occurrences at once' => [$before, self::calendar("DTSTART;VALUE=DATE:20261213\r\nDUE;VALUE=DATE:20261213\r\nRRULE:FREQ=DAILY\r\n"), '2026-12-12'],
			'moved forward past days the task isn\'t due' => [$before, self::calendar("DTSTART;VALUE=DATE:20261216\r\nDUE;VALUE=DATE:20261216\r\nRRULE:FREQ=WEEKLY;BYDAY=TH,WE\r\n"), '2026-12-10'],
			'moved back' => [$before, self::calendar("DTSTART;VALUE=DATE:20261209\r\nDUE;VALUE=DATE:20261209\r\nRRULE:FREQ=DAILY\r\n"), null],
			'completed occurrence (jtx Board, Thunderbird)' => [$before, self::calendar(self::MASTER, "RECURRENCE-ID;VALUE=DATE:20261210\r\nDTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nSTATUS:COMPLETED\r\nCOMPLETED:20261210T080000Z\r\n"), '2026-12-10'],
			'an occurrence changed but not completed' => [$before, self::calendar(self::MASTER, "RECURRENCE-ID;VALUE=DATE:20261210\r\nDTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nSUMMARY:Stretch longer\r\n"), null],
			'a completed occurrence already seen' => [['current' => '2026-12-10', 'override' => '2026-12-10', 'done' => false], self::calendar(self::MASTER, "RECURRENCE-ID;VALUE=DATE:20261210\r\nSTATUS:COMPLETED\r\n"), null],
			'a later occurrence completed too' => [['current' => '2026-12-10', 'override' => '2026-12-10', 'done' => false], self::calendar(self::MASTER, "RECURRENCE-ID;VALUE=DATE:20261210\r\nSTATUS:COMPLETED\r\n", "RECURRENCE-ID;VALUE=DATE:20261211\r\nPERCENT-COMPLETE:100\r\n"), '2026-12-11'],
			'whole series completed' => [$before, self::calendar(self::MASTER . "STATUS:COMPLETED\r\nCOMPLETED:20261210T080000Z\r\n"), '2026-12-10'],
			'series completed and already seen' => [['current' => '2026-12-10', 'override' => null, 'done' => true], self::calendar(self::MASTER . "STATUS:COMPLETED\r\n"), null],
			'never read before' => [null, self::calendar("DTSTART;VALUE=DATE:20261211\r\nDUE;VALUE=DATE:20261211\r\nRRULE:FREQ=DAILY\r\nSTATUS:COMPLETED\r\n"), null],
		];
	}

	#[DataProvider('writeStyles')]
	public function testTellsWhichOccurrenceAClientTickedOff(?array $before, string $ics, ?string $ticked): void {
		$this->assertSame($ticked, Occurrences::tickedOn($before, Occurrences::read($ics, self::tz()), $ics, self::tz()));
	}

	public function testReadsTheLatestCompletedOccurrence(): void {
		$ics = self::calendar(self::MASTER, "RECURRENCE-ID;VALUE=DATE:20261211\r\nSTATUS:COMPLETED\r\n", "RECURRENCE-ID;VALUE=DATE:20261210\r\nSTATUS:COMPLETED\r\n");

		$this->assertSame(['current' => '2026-12-10', 'override' => '2026-12-11', 'done' => false], Occurrences::read($ics, self::tz()));
	}

	public function testMovingForwardKeepsCompletedOccurrences(): void {
		$ics = self::calendar(self::MASTER, "RECURRENCE-ID;VALUE=DATE:20261210\r\nSTATUS:COMPLETED\r\n");

		$moved = Occurrences::moveForward($ics, '2026-12-10', self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertSame(['current' => '2026-12-11', 'override' => '2026-12-10', 'done' => false], Occurrences::read($moved['ics'], self::tz()));
	}

	public static function endings(): array {
		return [
			'open-ended' => ["DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY\r\n", false],
			'ends later' => ["DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY;UNTIL=20261231\r\n", false],
			'ends on the current occurrence' => ["DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY;UNTIL=20261210\r\n", false],
			'past its end date' => ["DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY;UNTIL=20261209\r\n", true],
			'past its end moment' => ["DTSTART:20261210T080000Z\r\nDUE:20261210T080000Z\r\nRRULE:FREQ=DAILY;UNTIL=20261209T080000Z\r\n", true],
			'completed as a whole' => ["DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY\r\nSTATUS:COMPLETED\r\n", true],
			'ends after a number of times, some left' => ["DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY;COUNT=1\r\n", false],
			'a one-off task' => ["DUE;VALUE=DATE:20261210\r\nSTATUS:COMPLETED\r\n", false],
		];
	}

	#[DataProvider('endings')]
	public function testTellsWhenASeriesHasEnded(string $body, bool $ended): void {
		$this->assertSame($ended, Occurrences::ended(self::ics($body), self::tz()));
	}

	public function testMovingForwardCountsDownWhatIsLeft(): void {
		$moved = Occurrences::moveForward(self::ics("DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY;COUNT=5\r\n"), '2026-12-11', self::tz(), self::now());

		$this->assertNotNull($moved);
		$this->assertSame('2026-12-12', $moved['to']);
		$this->assertStringContainsString("RRULE:FREQ=DAILY;COUNT=3\r\n", $moved['ics']);

		$back = Occurrences::moveTo($moved['ics'], '2026-12-10', self::tz(), self::now());
		$this->assertNotNull($back);
		$this->assertStringContainsString("RRULE:FREQ=DAILY;COUNT=5\r\n", $back);
	}

	public function testTheLastOccurrenceHasNothingToMoveTo(): void {
		$ics = self::ics("DTSTART;VALUE=DATE:20261210\r\nDUE;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY;COUNT=1\r\n");

		$this->assertNull(Occurrences::moveForward($ics, '2026-12-10', self::tz(), self::now()));
		$this->assertTrue(Occurrences::hasEnd($ics));
		$completed = Occurrences::complete($ics, self::now());
		$this->assertNotNull($completed);
		$this->assertTrue(Occurrences::ended($completed, self::tz()));
		$this->assertFalse(Occurrences::hasEnd(self::ics("DTSTART;VALUE=DATE:20261210\r\nRRULE:FREQ=DAILY\r\n")));
	}
}
