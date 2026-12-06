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
 * @template-extends QBMapper<Delivery>
 */
class DeliveryMapper extends QBMapper {
	/** How many deliveries each user keeps */
	public const KEEP = 20;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, Application::tableName('deliveries'), Delivery::class);
	}

	/**
	 * @return list<Delivery> Newest first
	 */
	public function findForUser(string $uid, int $limit = self::KEEP): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('received_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		/** @var list<Delivery> $entities Older servers declare a plain array. */
		$entities = $this->findEntities($qb);
		return $entities;
	}

	/**
	 * Record a delivery, dropping the user's oldest beyond {@see KEEP}.
	 */
	public function record(Delivery $delivery): void {
		$this->insert($delivery);
		$kept = array_map(fn (Delivery $d): int => $d->getId(), $this->findForUser($delivery->getUserId()));
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($delivery->getUserId())))
			->andWhere($qb->expr()->notIn('id', $qb->createNamedParameter($kept, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}

	public function deleteForUser(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}
}
