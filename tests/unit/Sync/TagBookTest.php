<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\TagBook;
use OCA\Habitica\Sync\TaskFields;
use OCA\Habitica\Sync\TaskMapper;
use PHPUnit\Framework\TestCase;

class TagBookTest extends TestCase {
	/** @var list<string> */
	private array $created = [];

	private function book(): TagBook {
		return new TagBook(
			[['id' => 'list', 'name' => 'Work'], ['id' => 'h', 'name' => 'Health'], ['id' => 'w2', 'name' => 'Work']],
			['list'],
			function (string $name): string {
				$this->created[] = $name;
				return 'new-' . $name;
			},
		);
	}

	public function testListTagsAreNotCategories(): void {
		$this->assertSame(['Health'], $this->book()->categories(['list', 'h', 'gone']));
	}

	public function testCategoriesFindTagsByNameAndCreateTheRest(): void {
		$book = $this->book();

		$this->assertSame(['h', 'w2', 'new-Errands'], $book->tagIds(['Health', 'Work', 'Errands']));
		$this->assertSame(['new-Errands'], $book->tagIds(['Errands']), 'created once');
		$this->assertSame(['Errands'], $this->created);
	}

	public function testMapperUsesTheBookBothWays(): void {
		$book = $this->book();

		$fields = TaskMapper::todoFields(['tags' => ['list', 'h']], tags: $book);
		$this->assertSame(['Health'], $fields->categories);

		$update = TaskMapper::todoUpdate(new TaskFields('x', categories: ['Errands']), ['categories'], current: ['tags' => ['list', 'h']], tags: $book);
		$this->assertSame(['list', 'new-Errands'], $update['tags'], 'the List Tag stays');
	}

	public function testVTodoCategoriesRoundTrip(): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:a\r\nSUMMARY:x\r\nCATEGORIES:B,A\r\nCATEGORIES:C\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";

		$this->assertSame(['A', 'B', 'C'], TaskMapper::fromVTodo(1, 'a.ics', $ics, 0)?->fields->categories);

		$updated = (string)TaskMapper::applyToVTodo($ics, new TaskFields('x', categories: ['Z']), ['categories'], new \DateTimeImmutable());
		$this->assertSame(['Z'], TaskMapper::fromVTodo(1, 'a.ics', $updated, 0)?->fields->categories);
		$cleared = (string)TaskMapper::applyToVTodo($updated, new TaskFields('x'), ['categories'], new \DateTimeImmutable());
		$this->assertStringNotContainsString('CATEGORIES', $cleared);
	}
}
