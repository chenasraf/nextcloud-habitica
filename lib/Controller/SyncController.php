<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Sync\SyncRunner;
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
 * @psalm-import-type HabiticaStatus from ResponseDefinitions
 * @psalm-import-type HabiticaSyncResult from ResponseDefinitions
 */
final class SyncController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private CredentialStore $credentials,
		private SyncedListMapper $syncedLists,
		private SyncRunner $runner,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the current user's sync status
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaStatus, array{}>
	 *
	 * 200: Status returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/status')]
	#[NoAdminRequired]
	public function status(): DataResponse {
		return new DataResponse($this->currentStatus());
	}

	/**
	 * Sync the current user's tasks with Habitica now
	 *
	 * @return DataResponse<Http::STATUS_OK, array{result: HabiticaSyncResult, status: HabiticaStatus}, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or Habitica rejected its credentials
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Sync finished, or was already running
	 */
	#[ApiRoute(verb: 'POST', url: '/api/sync')]
	#[NoAdminRequired]
	public function sync(): DataResponse {
		$uid = $this->requireUser();
		try {
			$result = $this->runner->run($uid);
		} catch (NotConnectedException) {
			throw new OCSBadRequestException($this->l10n->t('Connect your Habitica account first.'));
		} catch (InvalidCredentialsException) {
			throw new OCSBadRequestException($this->l10n->t('Habitica no longer accepts your User ID and API Token. Please connect your account again.'));
		} catch (HabiticaException) {
			throw new OCSException($this->l10n->t('Habitica could not be reached. Please try again later.'), Http::STATUS_BAD_GATEWAY);
		}
		return new DataResponse(['result' => $result->toArray(), 'status' => $this->currentStatus()]);
	}

	/**
	 * @return HabiticaStatus
	 */
	private function currentStatus(): array {
		$uid = $this->requireUser();
		$connected = $this->credentials->get($uid) !== null;
		return [
			'connected' => $connected,
			'username' => $connected ? $this->credentials->getUsername($uid) : null,
			'synced_lists' => $connected ? count($this->syncedLists->findForUser($uid)) : 0,
			'last_sync_at' => $connected ? $this->runner->lastSyncAt($uid) : null,
		];
	}

	private function requireUser(): string {
		if ($this->userId === null) {
			throw new OCSException('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		return $this->userId;
	}
}
