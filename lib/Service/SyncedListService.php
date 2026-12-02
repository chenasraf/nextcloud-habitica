<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Tasks\TaskListStore;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Which of a user's task lists sync with Habitica, which one is the Default List, and the List Tag
 * that stands for each of them in Habitica.
 *
 * @psalm-import-type HabiticaTaskList from ResponseDefinitions
 */
class SyncedListService {
	public function __construct(
		private SyncedListMapper $mapper,
		private LinkMapper $links,
		private CreatedTags $createdTags,
		private ActivityLog $activity,
		private TaskListStore $taskLists,
		private CredentialStore $credentials,
		private HabiticaClient $habitica,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Every task list the user can sync, marked with whether it is synced and which is the Default
	 * List. List Tags whose task list was renamed since are renamed to match.
	 *
	 * @return list<HabiticaTaskList>
	 */
	public function overview(string $uid): array {
		$lists = $this->taskLists->writableTaskLists($uid);
		$synced = $this->syncedByCalendar($uid);
		$credentials = $this->credentials->get($uid);

		$overview = [];
		foreach ($lists as $list) {
			$row = $synced[$list['id']] ?? null;
			if ($row !== null && $credentials !== null && $row->getListTagName() !== $list['name']) {
				$this->renameListTag($credentials, $row, $list['name']);
			}
			$overview[] = $list + [
				'synced' => $row !== null,
				'default' => $row?->isDefault() ?? false,
			];
		}
		return $overview;
	}

	/**
	 * Make exactly these task lists the Synced Lists. Lists that stop syncing keep all their tasks;
	 * nothing is deleted on either side.
	 *
	 * @param list<int> $calendarIds
	 * @param int|null $defaultId The Default List; when it isn't one of $calendarIds, the current
	 *                            Default List stays, or the first list becomes it
	 * @return list<HabiticaTaskList>
	 * @throws NotConnectedException
	 * @throws \InvalidArgumentException A list doesn't exist or the user can't add tasks to it
	 * @throws HabiticaException A List Tag could not be created
	 */
	public function update(string $uid, array $calendarIds, ?int $defaultId): array {
		$credentials = $this->credentials->get($uid) ?? throw new NotConnectedException();
		return $this->apply($uid, $credentials, $calendarIds, $defaultId, null);
	}

	/**
	 * Create a task list for Habitica and sync it, as the Default List when there is none yet.
	 *
	 * @return list<HabiticaTaskList>
	 * @throws NotConnectedException
	 * @throws HabiticaException
	 */
	public function createHabiticaList(string $uid, string $name): array {
		$credentials = $this->credentials->get($uid) ?? throw new NotConnectedException();
		// Reaching Habitica before creating the list keeps a rejected token from leaving an
		// unsynced list behind.
		$tags = $this->habitica->listTags($credentials);

		$calendarId = $this->taskLists->createTaskList($uid, $name);
		$synced = $this->syncedByCalendar($uid);
		$current = null;
		foreach ($synced as $row) {
			if ($row->isDefault()) {
				$current = $row->getCalendarId();
			}
		}
		return $this->apply($uid, $credentials, [...array_keys($synced), $calendarId], $current ?? $calendarId, $tags);
	}

	/**
	 * @param list<int> $calendarIds
	 * @param list<array{id: string, name: string}>|null $tags The user's Habitica tags, when already fetched
	 * @return list<HabiticaTaskList>
	 * @throws \InvalidArgumentException
	 * @throws HabiticaException
	 */
	private function apply(string $uid, Credentials $credentials, array $calendarIds, ?int $defaultId, ?array $tags): array {
		$names = [];
		foreach ($this->taskLists->writableTaskLists($uid) as $list) {
			$names[$list['id']] = $list['name'];
		}
		$calendarIds = array_values(array_unique($calendarIds));
		foreach ($calendarIds as $calendarId) {
			if (!isset($names[$calendarId])) {
				throw new \InvalidArgumentException('Unknown task list ' . $calendarId);
			}
		}

		$synced = $this->syncedByCalendar($uid);
		foreach ($synced as $calendarId => $row) {
			if (!in_array($calendarId, $calendarIds, true)) {
				$this->mapper->delete($row);
				unset($synced[$calendarId]);
			}
		}

		foreach ($calendarIds as $calendarId) {
			if (isset($synced[$calendarId])) {
				continue;
			}
			$tags ??= $this->habitica->listTags($credentials);
			$row = new SyncedList();
			$row->setUserId($uid);
			$row->setCalendarId($calendarId);
			$row->setListTagId($this->findOrCreateTag($credentials, $tags, $names[$calendarId]));
			$row->setListTagName($names[$calendarId]);
			$row->setIsDefault(false);
			$row->setCreatedAt($this->timeFactory->getTime());
			$synced[$calendarId] = $this->mapper->insert($row);
		}

		$this->applyDefault($synced, $calendarIds, $defaultId);

		return $this->overview($uid);
	}

	/**
	 * Forget the user's Synced Lists and Links, e.g. when their Habitica account is disconnected and
	 * its tags and To-Dos no longer apply.
	 */
	public function forget(string $uid): void {
		$this->mapper->deleteForUser($uid);
		$this->links->deleteForUser($uid);
		$this->createdTags->forget($uid);
		$this->activity->forget($uid);
	}

	/**
	 * @return array<int, SyncedList>
	 */
	private function syncedByCalendar(string $uid): array {
		$rows = [];
		foreach ($this->mapper->findForUser($uid) as $row) {
			$rows[$row->getCalendarId()] = $row;
		}
		return $rows;
	}

	/**
	 * @param list<array{id: string, name: string}> $tags The user's Habitica tags; a new tag is appended
	 */
	private function findOrCreateTag(Credentials $credentials, array &$tags, string $name): string {
		foreach ($tags as $tag) {
			if ($tag['name'] === $name) {
				return $tag['id'];
			}
		}
		$id = $this->habitica->createTag($credentials, $name);
		$tags[] = ['id' => $id, 'name' => $name];
		return $id;
	}

	private function renameListTag(Credentials $credentials, SyncedList $row, string $name): void {
		$tagId = $row->getListTagId();
		if ($tagId === null) {
			return;
		}
		try {
			$this->habitica->renameTag($credentials, $tagId, $name);
			$row->setListTagName($name);
			$this->mapper->update($row);
		} catch (HabiticaException $e) {
			$this->logger->warning('Could not rename the Habitica tag of a renamed task list', ['exception' => $e]);
		}
	}

	/**
	 * @param array<int, SyncedList> $synced
	 * @param list<int> $calendarIds
	 */
	private function applyDefault(array $synced, array $calendarIds, ?int $defaultId): void {
		if ($calendarIds === []) {
			return;
		}
		if ($defaultId === null || !in_array($defaultId, $calendarIds, true)) {
			$defaultId = null;
			foreach ($synced as $calendarId => $row) {
				if ($row->isDefault()) {
					$defaultId = $calendarId;
				}
			}
			$defaultId ??= $calendarIds[0];
		}
		foreach ($synced as $calendarId => $row) {
			$isDefault = $calendarId === $defaultId;
			if ($row->isDefault() !== $isDefault) {
				$row->setIsDefault($isDefault);
				$this->mapper->update($row);
			}
		}
	}
}
