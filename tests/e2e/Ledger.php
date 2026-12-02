<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\E2E;

use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Util\Json;

/**
 * Every Habitica item a run created, written to disk the moment it exists, so cleanup can remove
 * exactly those, even after a run that crashed halfway. Nothing else on the account is ever deleted:
 * an ID is only removed when it is in the ledger and its title still carries the test prefix.
 */
final class Ledger {
	public const PREFIX = '[nc-test] e2e';

	public function __construct(
		private string $path,
	) {
	}

	public function addTodo(string $id): void {
		$this->add('todos', $id);
	}

	public function addTag(string $id): void {
		$this->add('tags', $id);
	}

	/**
	 * @return list<string> What could not be removed, for the report
	 */
	public function cleanUp(HabiticaClient $habitica, Credentials $credentials): array {
		$entries = $this->read();
		$left = ['todos' => [], 'tags' => []];
		$problems = [];

		foreach ($entries['todos'] as $id) {
			try {
				$todo = $habitica->getTodo($credentials, $id);
				if ($todo === null) {
					continue;
				}
				if (!str_starts_with(Json::stringAt($todo, 'text') ?? '', self::PREFIX)) {
					$problems[] = "To-Do $id does not carry the test prefix, so it was left alone";
					continue;
				}
				$habitica->deleteTodo($credentials, $id);
			} catch (\Exception $e) {
				$left['todos'][] = $id;
				$problems[] = "To-Do $id: " . $e->getMessage();
			}
		}

		if ($entries['tags'] !== []) {
			try {
				$names = [];
				foreach ($habitica->listTags($credentials) as $tag) {
					$names[$tag['id']] = $tag['name'];
				}
				foreach ($entries['tags'] as $id) {
					if (!isset($names[$id])) {
						continue;
					}
					if (!str_starts_with($names[$id], self::PREFIX)) {
						$problems[] = "Tag $id does not carry the test prefix, so it was left alone";
						continue;
					}
					$habitica->deleteTag($credentials, $id);
				}
			} catch (\Exception $e) {
				$left['tags'] = $entries['tags'];
				$problems[] = 'Tags: ' . $e->getMessage();
			}
		}

		if ($left['todos'] === [] && $left['tags'] === []) {
			if (is_file($this->path)) {
				unlink($this->path);
			}
		} else {
			$this->write($left);
		}
		return $problems;
	}

	private function add(string $kind, string $id): void {
		$entries = $this->read();
		if (!in_array($id, $entries[$kind], true)) {
			$entries[$kind][] = $id;
			$this->write($entries);
		}
	}

	/**
	 * @return array{todos: list<string>, tags: list<string>}
	 */
	private function read(): array {
		$data = is_file($this->path) ? Json::asArray(json_decode((string)file_get_contents($this->path), true)) : [];
		$list = static fn (mixed $ids): array => array_values(array_filter(Json::asArray($ids), 'is_string'));
		return ['todos' => $list($data['todos'] ?? null), 'tags' => $list($data['tags'] ?? null)];
	}

	/**
	 * @param array{todos: list<string>, tags: list<string>} $entries
	 */
	private function write(array $entries): void {
		file_put_contents($this->path, json_encode($entries, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
	}
}
