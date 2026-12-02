<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Habitica\HabiticaException;

/**
 * One user's Habitica tags for the length of a sync pass: Categories are matched to tags by name,
 * and the List Tags of their Synced Lists are kept out of it.
 */
final class TagBook {
	/** @var array<string, string> Name by tag ID */
	private array $names = [];
	/** @var array<string, string> Tag ID by name */
	private array $ids = [];
	/** @var array<string, true> */
	private array $listTags = [];

	/**
	 * @param list<array{id: string, name: string}> $tags
	 * @param list<string> $listTagIds
	 * @param \Closure(string): string $create Creates a tag in Habitica and returns its ID
	 */
	public function __construct(
		array $tags,
		array $listTagIds,
		private \Closure $create,
	) {
		foreach ($listTagIds as $id) {
			$this->listTags[$id] = true;
		}
		foreach ($tags as $tag) {
			$this->names[$tag['id']] = $tag['name'];
			if (!isset($this->listTags[$tag['id']])) {
				$this->ids[$tag['name']] ??= $tag['id'];
			}
		}
	}

	/**
	 * The Categories these tags stand for; List Tags and tags Habitica no longer has are left out.
	 *
	 * @param list<string> $tagIds
	 * @return list<string>
	 */
	public function categories(array $tagIds): array {
		$names = [];
		foreach ($tagIds as $id) {
			if (!isset($this->listTags[$id]) && isset($this->names[$id]) && $this->names[$id] !== '') {
				$names[] = $this->names[$id];
			}
		}
		return $names;
	}

	/**
	 * The tag for each Category, creating the ones Habitica doesn't have yet.
	 *
	 * @param list<string> $categories
	 * @return list<string>
	 * @throws HabiticaException
	 */
	public function tagIds(array $categories): array {
		$ids = [];
		foreach ($categories as $name) {
			if (!isset($this->ids[$name])) {
				$id = ($this->create)($name);
				$this->ids[$name] = $id;
				$this->names[$id] = $name;
			}
			$ids[] = $this->ids[$name];
		}
		return $ids;
	}

	/**
	 * @param list<string> $tagIds
	 * @return list<string> Those that are List Tags
	 */
	public function listTagsAmong(array $tagIds): array {
		return array_values(array_filter($tagIds, fn (string $id): bool => isset($this->listTags[$id])));
	}
}
