<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\Outline;
use OCA\Habitica\Sync\Subtasks;
use OCA\Habitica\Sync\TaskFields;
use OCA\Habitica\Sync\TaskMapper;
use OCA\Habitica\Tasks\NextcloudTask;
use PHPUnit\Framework\TestCase;

class SubtasksTest extends TestCase {
	private static function task(string $uid, ?string $parent = null, bool $completed = false): NextcloudTask {
		return new NextcloudTask(1, $uid . '.ics', $uid, new TaskFields(ucfirst($uid), completed: $completed), $completed, false, $parent, 0);
	}

	public function testOutlineHoldsOnlyWhatIsBelowTheFirstLevel(): void {
		$tree = new Subtasks([
			self::task('root'),
			self::task('flat', 'root'),
			self::task('pack', 'root'),
			self::task('books', 'pack', true),
			self::task('paperbacks', 'books'),
		]);

		$this->assertSame(['Flat', 'Pack'], array_map(fn ($t) => $t->fields->title, $tree->children('root')));
		$this->assertSame("- [ ] Pack\n  - [x] Books\n    - [ ] Paperbacks", $tree->outline('root'));
	}

	public function testRelationLoopsEnd(): void {
		$tree = new Subtasks([self::task('root'), self::task('a', 'root'), self::task('b', 'a'), self::task('c', 'b'), self::task('a2', 'c')]);
		$looped = new Subtasks([self::task('a', 'c'), self::task('b', 'a'), self::task('c', 'b')]);

		$this->assertSame("- [ ] A\n  - [ ] B\n    - [ ] C\n      - [ ] A2", $tree->outline('root'));
		$this->assertSame("- [ ] B\n  - [ ] C", $looped->outline('a'));
	}

	public function testOutlineSplitsOffOnlyItsOwnShape(): void {
		$this->assertSame(['notes' => 'Notes', 'outline' => "- [ ] A\n  - [x] B"], Outline::split("Notes\n\n---\n- [ ] A\n  - [x] B"));
		$this->assertSame(['notes' => "Notes\n\n---\nA closing thought", 'outline' => ''], Outline::split("Notes\n\n---\nA closing thought"));
		$this->assertSame("Notes\n\n---\n- [ ] A", Outline::join('Notes', '- [ ] A'));
		$this->assertSame('Notes', Outline::join('Notes', ''));
		$this->assertSame("---\n- [ ] A", Outline::join('', '- [ ] A'));
		$this->assertSame(['notes' => '', 'outline' => '- [ ] A'], Outline::split("---\n- [ ] A"));
	}

	public function testOutlineNeverSyncsBackFromHabitica(): void {
		$fields = TaskMapper::todoFields(['text' => 'x', 'notes' => "Mine\n\n---\n- [ ] A"]);
		$this->assertSame('Mine', $fields->notes);
		$this->assertSame('- [ ] A', $fields->outline);

		$update = TaskMapper::todoUpdate(new TaskFields('x', 'Mine', outline: '- [x] A'), [TaskFields::OUTLINE]);
		$this->assertSame(['notes' => "Mine\n\n---\n- [x] A"], $update);
	}
}
