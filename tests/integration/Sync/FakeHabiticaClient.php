<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Integration\Sync;

use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;

/**
 * An in-memory Habitica account.
 */
class FakeHabiticaClient extends HabiticaClient {
	/** @var array<string, array<string, mixed>> To-Dos by ID */
	public array $todos = [];
	/** @var list<array{id: string, name: string}> */
	public array $tags = [];
	/** @var list<string> Titles whose creation fails */
	public array $failingTitles = [];
	private int $nextId = 1;

	public function __construct() {
	}

	public function listTodos(Credentials $credentials): array {
		return array_values($this->todos);
	}

	public function createTodo(Credentials $credentials, array $todo): array {
		if (in_array($todo['text'] ?? null, $this->failingTitles, true)) {
			throw new HabiticaException('Task text too long', 400);
		}
		$id = 'todo-' . $this->nextId++;
		$this->todos[$id] = ['id' => $id, 'completed' => false] + $todo;
		return $this->todos[$id];
	}

	public function listTags(Credentials $credentials): array {
		return $this->tags;
	}

	public function createTag(Credentials $credentials, string $name): string {
		$id = 'tag-' . $this->nextId++;
		$this->tags[] = ['id' => $id, 'name' => $name];
		return $id;
	}
}
