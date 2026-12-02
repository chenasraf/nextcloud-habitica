<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\SyncedListService;
use OCA\Habitica\Service\WebhookService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-api
 * @psalm-import-type HabiticaAccount from ResponseDefinitions
 */
final class AccountController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private CredentialStore $credentials,
		private SyncedListService $syncedLists,
		private WebhookService $webhooks,
		private HabiticaClient $habitica,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the Habitica account connected to the current user
	 *
	 * The API token is never returned.
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaAccount, array{}>
	 *
	 * 200: Account returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/account')]
	#[NoAdminRequired]
	public function show(): DataResponse {
		return new DataResponse($this->account());
	}

	/**
	 * Connect a Habitica account to the current user
	 *
	 * The credentials are checked against Habitica before they are stored.
	 *
	 * @param string $user_id Habitica User ID
	 * @param string $api_token Habitica API Token
	 * @return DataResponse<Http::STATUS_OK, HabiticaAccount, array{}>
	 * @throws OCSBadRequestException The credentials are missing or Habitica rejected them
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Account connected
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/account')]
	#[NoAdminRequired]
	public function update(string $user_id = '', string $api_token = ''): DataResponse {
		$uid = $this->requireUser();
		$credentials = new Credentials(trim($user_id), trim($api_token));
		if ($credentials->userId === '' || $credentials->apiToken === '') {
			throw new OCSBadRequestException($this->l10n->t('Both the User ID and the API Token are required.'));
		}

		try {
			$username = $this->habitica->getUsername($credentials);
		} catch (InvalidCredentialsException) {
			throw new OCSBadRequestException($this->l10n->t('Habitica did not accept this User ID and API Token.'));
		} catch (HabiticaException) {
			throw new OCSException($this->l10n->t('Habitica could not be reached. Please try again later.'), Http::STATUS_BAD_GATEWAY);
		}

		$this->credentials->save($uid, $credentials, $username);
		try {
			$this->webhooks->ensure($uid, $credentials);
		} catch (HabiticaException $e) {
			// Reconcile registers the webhook later; syncing works without it, only slower.
			$this->logger->warning('Could not register the Habitica webhook', ['uid' => $uid, 'exception' => $e]);
		}
		return new DataResponse($this->account());
	}

	/**
	 * Disconnect the Habitica account from the current user
	 *
	 * The chosen task lists are forgotten too, since their tags belong to that account. Nothing is
	 * deleted from the task lists, and only this server's webhook is removed from Habitica.
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaAccount, array{}>
	 *
	 * 200: Account disconnected
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/account')]
	#[NoAdminRequired]
	public function destroy(): DataResponse {
		$uid = $this->requireUser();
		$credentials = $this->credentials->get($uid);
		if ($credentials !== null) {
			try {
				$this->webhooks->remove($uid, $credentials);
			} catch (HabiticaException $e) {
				$this->logger->warning('Could not remove the Habitica webhook', ['uid' => $uid, 'exception' => $e]);
			}
		}
		$this->webhooks->forget($uid);
		$this->credentials->clear($uid);
		$this->syncedLists->forget($uid);
		return new DataResponse($this->account());
	}

	/**
	 * @return HabiticaAccount
	 */
	private function account(): array {
		$uid = $this->requireUser();
		$credentials = $this->credentials->get($uid);
		return [
			'connected' => $credentials !== null,
			'user_id' => $credentials?->userId,
			'username' => $credentials !== null ? $this->credentials->getUsername($uid) : null,
		];
	}

	private function requireUser(): string {
		if ($this->userId === null) {
			throw new OCSException('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		return $this->userId;
	}
}
