<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\MergePlanner;
use OCA\Habitica\Sync\TaskFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MergePlannerTest extends TestCase {
	private const EARLIER = 1_000;
	private const LATER = 2_000;

	/**
	 * @return array<string, array{TaskFields, TaskFields, int, TaskFields, int, TaskFields, list<string>, list<string>}>
	 *                                                                                                                    baseline, nextcloud, nextcloud modified, habitica, habitica modified, merged, write to nextcloud, write to habitica
	 */
	public static function cases(): array {
		$base = new TaskFields('Buy milk', 'note');
		return [
			'nothing changed' => [
				$base, $base, self::LATER, $base, self::EARLIER,
				$base, [], [],
			],
			'title changed in Nextcloud' => [
				$base, new TaskFields('Buy oat milk', 'note'), self::EARLIER, $base, self::LATER,
				new TaskFields('Buy oat milk', 'note'), [], ['title'],
			],
			'notes changed in Habitica' => [
				$base, $base, self::LATER, new TaskFields('Buy milk', 'two litres'), self::EARLIER,
				new TaskFields('Buy milk', 'two litres'), ['notes'], [],
			],
			'completed in Habitica' => [
				$base, $base, self::LATER, new TaskFields('Buy milk', 'note', true), self::EARLIER,
				new TaskFields('Buy milk', 'note', true), ['completed'], [],
			],
			'completed in Nextcloud' => [
				$base, new TaskFields('Buy milk', 'note', true), self::EARLIER, $base, self::LATER,
				new TaskFields('Buy milk', 'note', true), [], ['completed'],
			],
			'different fields on each side both survive' => [
				$base, new TaskFields('Buy oat milk', 'note'), self::EARLIER, new TaskFields('Buy milk', 'note', true), self::LATER,
				new TaskFields('Buy oat milk', 'note', true), ['completed'], ['title'],
			],
			'conflict: Habitica edited last' => [
				$base, new TaskFields('Buy oat milk', 'note'), self::EARLIER, new TaskFields('Buy soy milk', 'note'), self::LATER,
				new TaskFields('Buy soy milk', 'note'), ['title'], [],
			],
			'conflict: Nextcloud edited last' => [
				$base, new TaskFields('Buy oat milk', 'note'), self::LATER, new TaskFields('Buy soy milk', 'note'), self::EARLIER,
				new TaskFields('Buy oat milk', 'note'), [], ['title'],
			],
			'conflict at the same moment: Nextcloud wins' => [
				$base, new TaskFields('Buy oat milk', 'note'), self::LATER, new TaskFields('Buy soy milk', 'note'), self::LATER,
				new TaskFields('Buy oat milk', 'note'), [], ['title'],
			],
			'both made the same change' => [
				$base, new TaskFields('Buy oat milk', 'note'), self::EARLIER, new TaskFields('Buy oat milk', 'note'), self::LATER,
				new TaskFields('Buy oat milk', 'note'), [], [],
			],
			'reopened in Nextcloud' => [
				new TaskFields('Buy milk', 'note', true), $base, self::LATER, new TaskFields('Buy milk', 'note', true), self::EARLIER,
				$base, [], ['completed'],
			],
		];
	}

	/**
	 * @param list<string> $toNextcloud
	 * @param list<string> $toHabitica
	 */
	#[DataProvider('cases')]
	public function testMerge(
		TaskFields $baseline,
		TaskFields $nextcloud,
		int $nextcloudModified,
		TaskFields $habitica,
		int $habiticaModified,
		TaskFields $merged,
		array $toNextcloud,
		array $toHabitica,
	): void {
		$plan = MergePlanner::plan($baseline->hashes(), $nextcloud, $nextcloudModified, $habitica, $habiticaModified);

		$this->assertEquals($merged, $plan->merged);
		$this->assertSame($toNextcloud, $plan->nextcloud);
		$this->assertSame($toHabitica, $plan->habitica);
	}

	public function testBaselineWithoutCompletionAssumesBothWereOpen(): void {
		$baseline = (new TaskFields('Buy milk'))->hashes();
		unset($baseline['completed']);

		$plan = MergePlanner::plan($baseline, new TaskFields('Buy milk'), self::LATER, new TaskFields('Buy milk', '', true), self::EARLIER);

		$this->assertSame(['completed'], $plan->nextcloud, 'completion in Habitica wins even though Nextcloud was edited later');
	}

	public function testBaselineWithoutDifficultyTakesHabiticas(): void {
		$baseline = (new TaskFields('Buy milk'))->hashes();
		unset($baseline['difficulty']);

		$plan = MergePlanner::plan($baseline, new TaskFields('Buy milk', difficulty: 'trivial'), self::LATER, new TaskFields('Buy milk', difficulty: 'easy'), self::EARLIER);

		$this->assertSame(['difficulty'], $plan->nextcloud);
		$this->assertSame('easy', $plan->merged->difficulty);
	}

	public function testDifficultyChangedInNextcloudReachesHabitica(): void {
		$base = new TaskFields('x', difficulty: 'hard');

		$plan = MergePlanner::plan($base->hashes(), new TaskFields('x', difficulty: 'easy'), self::EARLIER, $base, self::LATER);

		$this->assertSame(['difficulty'], $plan->habitica);
	}

	public function testUnknownBaselineFallsBackToTheLatestEdit(): void {
		$plan = MergePlanner::plan([], new TaskFields('A'), self::EARLIER, new TaskFields('B'), self::LATER);

		$this->assertSame(['title'], $plan->nextcloud);
		$this->assertSame('B', $plan->merged->title);
	}
}
