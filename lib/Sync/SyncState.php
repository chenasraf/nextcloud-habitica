<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Util\Json;

/**
 * Both sides of one user's sync as loaded at the start of a pass, with lookups by every key the
 * pass needs.
 */
final class SyncState {
	/** @var array<string, Link> by "calendarId/objectUri" */
	private array $linksByTask = [];
	/** @var array<string, Link> by Habitica ID */
	private array $linksByTodo = [];
	/** @var array<string, string> Habitica ID by alias */
	private array $aliases = [];
	/** @var list<Link> Links as loaded, before this pass added any */
	private array $existingLinks;
	/** @var array<int, true> Links changed during the pass, by object ID */
	private array $touched = [];
	/** @var array<string, list<Link>> Checklist Item Links by the Habitica ID of their To-Do */
	private array $itemLinks = [];
	/** @var array<string, Link> Daily Links by the Daily's Habitica ID */
	private array $dailyLinks = [];

	/**
	 * @param list<SyncedList> $lists Every Synced List, including those still waiting for their First Sync
	 * @param array<array-key, array<array-key, mixed>> $todos Open To-Dos by Habitica ID
	 * @param list<Link> $links
	 */
	public function __construct(
		public readonly array $lists,
		public array $todos,
		array $links,
	) {
		$this->existingLinks = [];
		foreach ($links as $link) {
			$parentId = $link->getParentId();
			if ($link->isChecklistItem() && $parentId !== null) {
				$this->itemLinks[$parentId][] = $link;
				continue;
			}
			// A Daily is not a To-Do: the To-Do passes must not merge or delete it, yet its task is
			// linked and must not get a To-Do of its own.
			if ($link->isDaily()) {
				$this->addDailyLink($link);
				continue;
			}
			$this->existingLinks[] = $link;
			$this->addLink($link);
		}
		foreach ($todos as $id => $todo) {
			$alias = Json::stringAt($todo, 'alias');
			if ($alias !== null) {
				$this->aliases[$alias] = (string)$id;
			}
		}
	}

	public function addLink(Link $link): void {
		$this->linksByTask[$link->getCalendarId() . '/' . $link->getObjectUri()] = $link;
		$this->linksByTodo[$link->getHabiticaId()] = $link;
	}

	/**
	 * The task's To-Do was replaced by a Daily: the To-Do passes leave the old pair alone.
	 */
	public function replaceTodoLink(Link $todoLink, Link $dailyLink): void {
		$this->touch($todoLink);
		unset($this->linksByTodo[$todoLink->getHabiticaId()], $this->todos[$todoLink->getHabiticaId()]);
		$this->addDailyLink($dailyLink);
	}

	/**
	 * The task's Daily was replaced by a To-Do.
	 */
	public function replaceDailyLink(Link $dailyLink, Link $todoLink): void {
		unset($this->dailyLinks[$dailyLink->getHabiticaId()]);
		$this->addLink($todoLink);
	}

	/**
	 * The Daily Link is gone: one side of the pair was deleted.
	 */
	public function dropDailyLink(Link $link): void {
		unset($this->dailyLinks[$link->getHabiticaId()], $this->linksByTask[$link->getCalendarId() . '/' . $link->getObjectUri()]);
	}

	public function addDailyLink(Link $link): void {
		$this->linksByTask[$link->getCalendarId() . '/' . $link->getObjectUri()] = $link;
		$this->dailyLinks[$link->getHabiticaId()] = $link;
	}

	/**
	 * @return array<string, Link> by the Daily's Habitica ID
	 */
	public function dailyLinks(): array {
		return $this->dailyLinks;
	}

	public function linkForDaily(string|int $habiticaId): ?Link {
		return $this->dailyLinks[(string)$habiticaId] ?? null;
	}

	/**
	 * Links that existed when the pass started. Links made during the pass pair items the pass
	 * already wrote, and the task snapshot taken at its start doesn't hold the tasks it created.
	 *
	 * @return list<Link>
	 */
	public function existingLinks(): array {
		return array_values(array_filter($this->existingLinks, fn (Link $link): bool => !isset($this->touched[spl_object_id($link)])));
	}

	/**
	 * Leave the Link out of the rest of the pass, e.g. because its task just moved to another list
	 * and the snapshot no longer shows it where the Link points.
	 */
	public function touch(Link $link): void {
		$this->touched[spl_object_id($link)] = true;
	}

	/**
	 * @return list<Link>
	 */
	public function itemLinks(string $todoId): array {
		return $this->itemLinks[$todoId] ?? [];
	}

	public function linkForTask(int $calendarId, string $objectUri): ?Link {
		return $this->linksByTask[$calendarId . '/' . $objectUri] ?? null;
	}

	public function linkForTodo(string|int $habiticaId): ?Link {
		return $this->linksByTodo[(string)$habiticaId] ?? null;
	}

	/**
	 * @return array<array-key, mixed>|null
	 */
	public function todoByAlias(string $alias): ?array {
		$id = $this->aliases[$alias] ?? null;
		return $id !== null ? ($this->todos[$id] ?? null) : null;
	}

	/**
	 * The first Synced List, in the user's order, whose List Tag is among these tags.
	 *
	 * @param list<string> $tagIds
	 */
	public function listForTags(array $tagIds): ?SyncedList {
		foreach ($this->lists as $list) {
			if ($list->getListTagId() !== null && in_array($list->getListTagId(), $tagIds, true)) {
				return $list;
			}
		}
		return null;
	}

	public function defaultList(): ?SyncedList {
		foreach ($this->lists as $list) {
			if ($list->isDefault()) {
				return $list;
			}
		}
		return null;
	}

	/**
	 * Whether the list's First Sync is done, so regular syncs include it.
	 */
	public function isActive(SyncedList $list): bool {
		return $list->getFirstSyncedAt() !== null;
	}

	/**
	 * Whether the task list is a Synced List whose First Sync is done.
	 */
	public function isActiveCalendar(int $calendarId): bool {
		foreach ($this->lists as $list) {
			if ($list->getCalendarId() === $calendarId) {
				return $this->isActive($list);
			}
		}
		return false;
	}
}
