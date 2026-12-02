<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Db;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<SyncedList>
 */
class SyncedListMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, Application::tableName('synced_lists'), SyncedList::class);
	}

	/**
	 * @return list<SyncedList>
	 */
	public function findForUser(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id');
		return $this->findEntities($qb);
	}

	/**
	 * Every user who syncs this task list; a shared list can be synced by several.
	 *
	 * @return list<SyncedList>
	 */
	public function findForCalendar(int $calendarId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('calendar_id', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/**
	 * @return list<string> Users with at least one Synced List
	 */
	public function findUserIds(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('user_id')->from($this->getTableName());
		$result = $qb->executeQuery();
		$uids = [];
		while (($row = $result->fetch()) !== false) {
			$uid = Json::stringAt($row, 'user_id');
			if ($uid !== null) {
				$uids[] = $uid;
			}
		}
		$result->closeCursor();
		return $uids;
	}

	public function deleteForUser(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}
}
