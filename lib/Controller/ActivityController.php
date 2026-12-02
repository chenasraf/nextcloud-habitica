<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Db\ActivityMapper;
use OCA\Habitica\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * @psalm-api
 * @psalm-import-type HabiticaActivity from ResponseDefinitions
 */
final class ActivityController extends OCSController {
	private const MAX_LIMIT = 100;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private ActivityMapper $activity,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get what sync did recently, newest first
	 *
	 * @param int<1, 100> $limit How many entries to return
	 * @param int<0, max> $offset How many of the newest entries to skip
	 * @return DataResponse<Http::STATUS_OK, array{items: list<HabiticaActivity>, more: bool}, array{}>
	 *
	 * 200: Activity returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/activity')]
	#[NoAdminRequired]
	public function index(int $limit = 20, int $offset = 0): DataResponse {
		if ($this->userId === null) {
			throw new OCSException('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		$limit = max(1, min($limit, self::MAX_LIMIT));
		$rows = $this->activity->findForUser($this->userId, $limit + 1, max(0, $offset));

		$items = [];
		foreach (array_slice($rows, 0, $limit) as $row) {
			$items[] = [
				'id' => $row->getId(),
				'type' => $row->getType(),
				'title' => $row->getTitle(),
				'exp' => $row->getExp(),
				'gp' => $row->getGp(),
				'level_up' => $row->getLevelUp() === true,
				'at' => $row->getCreatedAt(),
			];
		}
		return new DataResponse(['items' => $items, 'more' => count($rows) > $limit]);
	}
}
