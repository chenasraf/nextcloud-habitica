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

	public function withoutWaiting(): static {
		return $this;
	}

	public ?HabiticaException $failure = null;

	public function listTodos(Credentials $credentials): array {
		if ($this->failure !== null) {
			throw $this->failure;
		}
		return array_values($this->todos);
	}

	/** @var array<string, array<string, mixed>> Dailies by ID */
	public array $dailies = [];
	/** @var array{timezoneOffset: int, dayStart: int, lastCron: int|null} Reset this morning, at 08:00 local time */
	public array $daySettings = ['timezoneOffset' => -120, 'dayStart' => 0, 'lastCron' => 1_799_992_800];

	/** @var list<string> IDs of Dailies Habitica leaves out of its list, though it still has them */
	public array $unlistedDailies = [];

	public function listDailies(Credentials $credentials): array {
		return array_values(array_filter($this->dailies, fn (array $daily): bool => !in_array($daily['id'], $this->unlistedDailies, true)));
	}

	public function getDaySettings(Credentials $credentials): array {
		return $this->daySettings;
	}

	/**
	 * Habitica keeps each alias to one task of the user.
	 *
	 * @param array<string, mixed> $task
	 */
	private function checkAlias(array $task): void {
		$alias = $task['alias'] ?? null;
		foreach ([...$this->todos, ...$this->completed, ...$this->dailies] as $existing) {
			if ($alias !== null && ($existing['alias'] ?? null) === $alias) {
				throw new HabiticaException(($task['type'] ?? 'todo') . ' validation failed', 400);
			}
		}
	}

	public function createTodo(Credentials $credentials, array $todo): array {
		if (in_array($todo['text'] ?? null, $this->failingTitles, true)) {
			throw new HabiticaException('Task text too long', 400);
		}
		$this->checkAlias($todo);
		$id = 'todo-' . $this->nextId++;
		$this->todos[$id] = $this->withReminderIds(['id' => $id, 'completed' => false] + $todo);
		return $this->todos[$id];
	}

	/** @var array<string, array<string, mixed>> Completed To-Dos by ID */
	public array $completed = [];
	/** @var list<string> "up:<id>" / "down:<id>" in order */
	public array $scores = [];
	/** @var list<string> IDs of To-Dos updated */
	public array $updates = [];
	public string $now = '2027-01-15T08:00:00.000Z';

	/** @var array<string, array<string, mixed>> Completed To-Dos Habitica no longer lists but still has */
	public array $archived = [];
	/** @var list<string> IDs of To-Dos deleted */
	public array $deleted = [];

	public function listCompletedTodos(Credentials $credentials): array {
		return array_values($this->completed);
	}

	public function getTodo(Credentials $credentials, string $todoId): ?array {
		return $this->todos[$todoId] ?? $this->completed[$todoId] ?? $this->archived[$todoId] ?? $this->dailies[$todoId] ?? null;
	}

	public function deleteTodo(Credentials $credentials, string $todoId): void {
		$this->deleted[] = $todoId;
		unset($this->todos[$todoId], $this->completed[$todoId], $this->archived[$todoId]);
	}

	public function updateTodo(Credentials $credentials, string $todoId, array $changes): void {
		$this->updates[] = $todoId;
		if (isset($this->todos[$todoId])) {
			$this->todos[$todoId] = $this->withReminderIds($changes + $this->todos[$todoId]);
			$this->todos[$todoId]['updatedAt'] = $this->now;
		} elseif (isset($this->completed[$todoId])) {
			$this->completed[$todoId] = $this->withReminderIds($changes + $this->completed[$todoId]);
			$this->completed[$todoId]['updatedAt'] = $this->now;
		}
	}

	/**
	 * Habitica gives each new reminder an ID.
	 *
	 * @param array<string, mixed> $todo
	 * @return array<string, mixed>
	 */
	private function withReminderIds(array $todo): array {
		// Habitica gives each new checklist item an ID too.
		if (is_array($todo['checklist'] ?? null)) {
			foreach ($todo['checklist'] as $i => $item) {
				$todo['checklist'][$i] += ['id' => 'item-' . $this->nextId++];
			}
		}
		if (is_array($todo['reminders'] ?? null)) {
			foreach ($todo['reminders'] as $i => $reminder) {
				$todo['reminders'][$i] += ['id' => 'reminder-' . $this->nextId++];
			}
		}
		return $todo;
	}

	public function scoreTodo(Credentials $credentials, string $todoId, bool $up): array {
		$this->scores[] = ($up ? 'up:' : 'down:') . $todoId;
		if ($up && isset($this->todos[$todoId])) {
			$this->completed[$todoId] = ['completed' => true, 'updatedAt' => $this->now] + $this->todos[$todoId];
			unset($this->todos[$todoId]);
		} elseif (!$up && isset($this->completed[$todoId])) {
			$this->todos[$todoId] = ['completed' => false, 'updatedAt' => $this->now] + $this->completed[$todoId];
			unset($this->completed[$todoId]);
		}
		$sign = $up ? 1 : -1;
		$this->stats['exp'] += $sign * 12.5;
		$this->stats['gp'] += $sign * 2.25;
		return ['delta' => $sign] + $this->stats;
	}

	/** @var list<string> IDs of Dailies updated */
	public array $dailyUpdates = [];

	public function createDaily(Credentials $credentials, array $daily): array {
		if (in_array($daily['text'] ?? null, $this->failingTitles, true)) {
			throw new HabiticaException('Task text too long', 400);
		}
		$this->checkAlias(['type' => 'daily'] + $daily);
		$id = 'daily-' . $this->nextId++;
		$this->dailies[$id] = $this->withReminderIds(['id' => $id, 'type' => 'daily', 'completed' => false, 'updatedAt' => $this->now] + $daily);
		return $this->dailies[$id];
	}

	public function updateDaily(Credentials $credentials, string $dailyId, array $changes): void {
		$this->dailyUpdates[] = $dailyId;
		if (isset($this->dailies[$dailyId])) {
			$this->dailies[$dailyId] = ['updatedAt' => $this->now] + $changes + $this->dailies[$dailyId];
		}
	}

	/** @var list<string> IDs of Dailies deleted */
	public array $deletedDailies = [];

	public function deleteDaily(Credentials $credentials, string $dailyId): void {
		$this->deletedDailies[] = $dailyId;
		unset($this->dailies[$dailyId]);
	}

	public function scoreDaily(Credentials $credentials, string $dailyId): array {
		$this->scores[] = 'up:' . $dailyId;
		$this->dailies[$dailyId]['completed'] = true;
		$this->stats['exp'] += 7.5;
		$this->stats['gp'] += 1.5;
		return ['delta' => 1] + $this->stats;
	}

	/** @var list<string> */
	public array $checklistCalls = [];

	public function addChecklistItem(Credentials $credentials, string $todoId, string $text): array {
		$this->checklistCalls[] = 'add:' . $text;
		$task = &$this->task($todoId);
		$task['checklist'][] = ['id' => 'item-' . $this->nextId++, 'text' => $text, 'completed' => false];
		return $task;
	}

	public function renameChecklistItem(Credentials $credentials, string $todoId, string $itemId, string $text): void {
		$this->checklistCalls[] = 'rename:' . $text;
		$this->editItem($todoId, $itemId, fn (array $item): array => ['text' => $text] + $item);
	}

	public function toggleChecklistItem(Credentials $credentials, string $todoId, string $itemId): void {
		$this->checklistCalls[] = 'toggle:' . $itemId;
		$this->editItem($todoId, $itemId, fn (array $item): array => ['completed' => !$item['completed']] + $item);
	}

	public function deleteChecklistItem(Credentials $credentials, string $todoId, string $itemId): void {
		$this->checklistCalls[] = 'delete:' . $itemId;
		if (!isset($this->dailies[$todoId]) && !isset($this->todos[$todoId])) {
			return;
		}
		$task = &$this->task($todoId);
		$task['checklist'] = array_values(array_filter($task['checklist'] ?? [], fn (array $item) => $item['id'] !== $itemId));
	}

	/**
	 * The To-Do or Daily a checklist belongs to.
	 *
	 * @return array<string, mixed>
	 */
	private function &task(string $id): array {
		if (isset($this->dailies[$id])) {
			return $this->dailies[$id];
		}
		$this->todos[$id] ??= [];
		return $this->todos[$id];
	}

	/**
	 * @param \Closure(array): array $change
	 */
	private function editItem(string $todoId, string $itemId, \Closure $change): void {
		if (!isset($this->dailies[$todoId]) && !isset($this->todos[$todoId])) {
			return;
		}
		$task = &$this->task($todoId);
		foreach ($task['checklist'] ?? [] as $i => $item) {
			if ($item['id'] === $itemId) {
				$task['checklist'][$i] = $change($item);
			}
		}
	}

	/** @var array{exp: float, gp: float, lvl: int} */
	public array $stats = ['exp' => 100.0, 'gp' => 50.0, 'lvl' => 3];

	public function getStats(Credentials $credentials): array {
		return $this->stats;
	}

	/**
	 * What a person does in the Habitica app: edit fields, which bumps updatedAt.
	 *
	 * @param array<string, mixed> $changes
	 */
	public function editInApp(string $todoId, array $changes, string $at): void {
		if (($changes['completed'] ?? null) === true && isset($this->todos[$todoId])) {
			$this->completed[$todoId] = $changes + ['updatedAt' => $at] + $this->todos[$todoId];
			unset($this->todos[$todoId]);
			return;
		}
		$this->todos[$todoId] = $changes + ['updatedAt' => $at] + $this->todos[$todoId];
	}

	public function listTags(Credentials $credentials): array {
		return $this->tags;
	}

	public function createTag(Credentials $credentials, string $name): string {
		$id = 'tag-' . $this->nextId++;
		$this->tags[] = ['id' => $id, 'name' => $name];
		return $id;
	}

	/** @var list<string> */
	public array $deletedTags = [];

	public function deleteTag(Credentials $credentials, string $tagId): void {
		$this->deletedTags[] = $tagId;
		$this->tags = array_values(array_filter($this->tags, fn (array $tag) => $tag['id'] !== $tagId));
	}
}
