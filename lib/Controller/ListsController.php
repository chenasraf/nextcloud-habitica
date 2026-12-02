<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Service\SyncedListService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;

/**
 * @psalm-api
 * @psalm-import-type HabiticaTaskList from ResponseDefinitions
 */
final class ListsController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private SyncedListService $syncedLists,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the task lists that can sync with Habitica
	 *
	 * @return DataResponse<Http::STATUS_OK, array{lists: list<HabiticaTaskList>}, array{}>
	 *
	 * 200: Task lists returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/lists')]
	#[NoAdminRequired]
	public function index(): DataResponse {
		return new DataResponse(['lists' => $this->syncedLists->overview($this->requireUser())]);
	}

	/**
	 * Choose which task lists sync with Habitica
	 *
	 * @param list<int> $lists IDs of the task lists to sync
	 * @param int|null $default ID of the Default List
	 * @return DataResponse<Http::STATUS_OK, array{lists: list<HabiticaTaskList>}, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or a task list can't be synced
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Synced Lists updated
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/lists')]
	#[NoAdminRequired]
	public function update(array $lists = [], ?int $default = null): DataResponse {
		$ids = array_map(static fn (mixed $id): int => is_numeric($id) ? (int)$id : 0, $lists);
		return $this->guard(fn () => $this->syncedLists->update($this->requireUser(), $ids, $default));
	}

	/**
	 * Create a task list for Habitica and sync it
	 *
	 * @param string $name Name of the new task list
	 * @return DataResponse<Http::STATUS_OK, array{lists: list<HabiticaTaskList>}, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Task list created and synced
	 */
	#[ApiRoute(verb: 'POST', url: '/api/lists')]
	#[NoAdminRequired]
	public function create(string $name = ''): DataResponse {
		$name = trim($name) !== '' ? trim($name) : $this->l10n->t('Habitica');
		return $this->guard(fn () => $this->syncedLists->createHabiticaList($this->requireUser(), $name));
	}

	/**
	 * @param callable(): list<HabiticaTaskList> $action
	 * @return DataResponse<Http::STATUS_OK, array{lists: list<HabiticaTaskList>}, array{}>
	 * @throws OCSBadRequestException
	 * @throws OCSException
	 */
	private function guard(callable $action): DataResponse {
		try {
			return new DataResponse(['lists' => $action()]);
		} catch (NotConnectedException) {
			throw new OCSBadRequestException($this->l10n->t('Connect your Habitica account first.'));
		} catch (\InvalidArgumentException) {
			throw new OCSBadRequestException($this->l10n->t('One of the chosen task lists cannot be synced.'));
		} catch (InvalidCredentialsException) {
			throw new OCSBadRequestException($this->l10n->t('Habitica no longer accepts your User ID and API Token. Please connect your account again.'));
		} catch (HabiticaException) {
			throw new OCSException($this->l10n->t('Habitica could not be reached. Please try again later.'), Http::STATUS_BAD_GATEWAY);
		}
	}

	private function requireUser(): string {
		if ($this->userId === null) {
			throw new OCSException('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		return $this->userId;
	}
}
