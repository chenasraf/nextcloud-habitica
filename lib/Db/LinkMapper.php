<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Db;

use OCA\Habitica\AppInfo\Application;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Link>
 */
class LinkMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, Application::tableName('links'), Link::class);
	}

	/**
	 * @return list<Link>
	 */
	public function findForUser(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id');
		/** @var list<Link> $entities Older servers declare a plain array. */
		$entities = $this->findEntities($qb);
		return $entities;
	}

	public function findForTask(string $uid, int $calendarId, string $objectUri): ?Link {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('calendar_id', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('object_uri', $qb->createNamedParameter($objectUri)));
		return $this->findEntities($qb)[0] ?? null;
	}

	/**
	 * The Links of a To-Do's Checklist Items.
	 *
	 * @return list<Link>
	 */
	public function findForParent(string $uid, string $habiticaId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('parent_id', $qb->createNamedParameter($habiticaId)))
			->orderBy('id');
		/** @var list<Link> $entities Older servers declare a plain array. */
		$entities = $this->findEntities($qb);
		return $entities;
	}

	public function findForTodo(string $uid, string $habiticaId): ?Link {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('habitica_id', $qb->createNamedParameter($habiticaId)));
		return $this->findEntities($qb)[0] ?? null;
	}

	public function deleteForParent(string $uid, string $habiticaId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('parent_id', $qb->createNamedParameter($habiticaId)));
		$qb->executeStatement();
	}

	/**
	 * Forget the user's Daily Links; the Dailies and Recurring Tasks themselves stay.
	 */
	public function deleteDailiesForUser(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('habitica_type', $qb->createNamedParameter(Link::TYPE_DAILY)));
		$qb->executeStatement();
	}

	public function deleteForUser(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}
}
