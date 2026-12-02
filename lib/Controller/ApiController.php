<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\AppInfo;
use OCA\Habitica\Service\HabiticaService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

final class ApiController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $config,
		private IL10N $l10n,
		private IUserSession $userSession,
		private ICrypto $crypto,
		private LoggerInterface $logger,
		private HabiticaService $habiticaService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Build a per-user config key by appending "-{userId}".
	 *
	 * @param string $base Base key (e.g., "user_id" or "api_key")
	 * @return string Key scoped to the current user (e.g., "user_id-chen")
	 */
	private function keyForUser(string $base): string {
		$user = $this->userSession->getUser();
		$uid = $user ? $user->getUID() : '';
		return $base . '-' . $uid;
	}

	/**
	 * Decrypt a value previously stored with {@see ICrypto::encrypt()}.
	 *
	 * @param string $ciphertext Encrypted value.
	 * @return string|null Plaintext on success, or null if empty/invalid.
	 */
	private function decryptOrNull(string $ciphertext): ?string {
		if ($ciphertext === '') {
			return null;
		}
		try {
			$plain = $this->crypto->decrypt($ciphertext);
			// ICrypto::decrypt returns a string; normalize empty to null
			return $plain !== '' ? $plain : null;
		} catch (\Throwable $e) {
			// If decryption fails (e.g., key rotation), treat as absent
			return null;
		}
	}

	/**
	 * GET /api/settings
	 *
	 * Fetch Habitica settings for the current user from IAppConfig.
	 * Stored keys are scoped per-user (e.g., "user_id-{uid}", "api_key-{uid}").
	 *
	 * @return DataResponse<Http::STATUS_OK, array{
	 *   user_id: string|null,
	 *   api_key: string|null
	 * }, array{}>
	 *
	 * 200: Settings returned successfully.
	 */
	#[ApiRoute(verb: 'GET', url: '/api/settings')]
	#[NoAdminRequired]
	public function getSettings(): DataResponse {
		$appId = AppInfo\Application::APP_ID;

		$userIdKey = $this->keyForUser('user_id');
		$apiKeyKey = $this->keyForUser('api_key');

		$userIdRaw = $this->config->getValueString($appId, $userIdKey, '');
		$apiKeyEnc = $this->config->getValueString($appId, $apiKeyKey, '');

		return new DataResponse([
			'user_id' => $userIdRaw !== '' ? $userIdRaw : null,
			'api_key' => $this->decryptOrNull($apiKeyEnc),
		]);
	}

	/**
	 * POST /api/settings
	 *
	 * Update Habitica settings for the current user in IAppConfig.
	 * Stored keys are scoped per-user (e.g., "user_id-{uid}", "api_key-{uid}").
	 *
	 * @param array{
	 *   user_id?: string,
	 *   api_key?: string
	 * } $data Incoming settings. Missing/empty values clear the corresponding keys.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{
	 *   user_id: string|null,
	 *   api_key: string|null
	 * }, array{}>
	 *
	 * 200: Settings saved successfully.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/settings')]
	#[NoAdminRequired]
	public function postSettings(mixed $data = []): DataResponse {
		$appId = AppInfo\Application::APP_ID;

		$userIdKey = $this->keyForUser('user_id');
		$apiKeyKey = $this->keyForUser('api_key');

		// Normalize inputs (empty string -> null)
		$userId = isset($data['user_id']) && is_string($data['user_id']) ? trim($data['user_id']) : null;
		$apiKey = isset($data['api_key']) && is_string($data['api_key']) ? trim($data['api_key']) : null;

		// Persist user_id (null clears)
		if ($userId === null || $userId === '') {
			$this->config->deleteKey($appId, $userIdKey);
		} else {
			$this->config->setValueString($appId, $userIdKey, $userId);
		}

		// Persist api_key encrypted (null clears)
		if ($apiKey === null || $apiKey === '') {
			$this->config->deleteKey($appId, $apiKeyKey);
		} else {
			// Encrypt at rest
			$encrypted = $this->crypto->encrypt($apiKey);
			$this->config->setValueString($appId, $apiKeyKey, $encrypted);
		}

		return new DataResponse([
			'user_id' => $userId !== '' ? $userId : null,
			// Return plaintext back to the caller (current user) so the UI can reflect it.
			'api_key' => $apiKey !== '' ? $apiKey : null,
		]);
	}

	/**
	 * POST /api/webhook
	 *
	 * Handle incoming webhook events from Habitica API.
	 * This is a public endpoint that handles incoming events for processing.
	 *
	 * @param mixed $data Webhook payload from Habitica
	 *
	 * @return DataResponse<Http::STATUS_OK, array{
	 *   success: bool,
	 *   message: string
	 * }, array{}>
	 *
	 * 200: Webhook received successfully.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/webhook')]
	#[NoCSRFRequired]
	#[PublicPage]
	public function webhook(mixed $data = []): DataResponse {
		// Log the incoming webhook event
		$this->logger->info('Habitica webhook received', [
			'data' => $data,
			'headers' => [
				'x-client-id' => $this->request->getHeader('x-client-id'),
				'x-webhook-id' => $this->request->getHeader('x-webhook-id'),
				'user-agent' => $this->request->getHeader('user-agent'),
			],
		]);

		// Return success response
		return new DataResponse([
			'success' => true,
			'message' => 'Webhook received',
		]);
	}

	/**
	 * POST /api/sync
	 *
	 * Sync tasks between CalDAV and Habitica.
	 *
	 * @param string $direction Sync direction: 'both' (default), 'caldav-to-habitica', or 'habitica-to-caldav'
	 *
	 * @return DataResponse<Http::STATUS_OK, array{
	 *   success: bool,
	 *   direction: string,
	 *   caldav_to_habitica?: array{
	 *     created: int,
	 *     failed: int,
	 *     skipped: int,
	 *     results: list<array{task: array<string, mixed>, success: bool, habitica_id: string|null, error: string|null}>
	 *   },
	 *   habitica_to_caldav?: array{
	 *     created: int,
	 *     updated: int,
	 *     failed: int,
	 *     skipped: int,
	 *     results: list<array{task: array<string, mixed>, success: bool, caldav_uri: string|null, error: string|null}>
	 *   }
	 * }, array{}>
	 *
	 * 200: Sync completed successfully.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/sync')]
	#[NoAdminRequired]
	public function sync(string $direction = 'both'): DataResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new DataResponse([
				'success' => false,
				'error' => 'User not authenticated',
			], Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();

		// Validate direction parameter
		$validDirections = ['both', 'caldav-to-habitica', 'habitica-to-caldav'];
		if (!in_array($direction, $validDirections)) {
			return new DataResponse([
				'success' => false,
				'error' => 'Invalid direction. Must be one of: ' . implode(', ', $validDirections),
			], Http::STATUS_BAD_REQUEST);
		}

		$this->logger->info('Starting sync', [
			'userId' => $userId,
			'direction' => $direction,
		]);

		$response = [
			'success' => true,
			'direction' => $direction,
		];

		try {
			// Sync CalDAV to Habitica
			if ($direction === 'both' || $direction === 'caldav-to-habitica') {
				$this->logger->info('Syncing CalDAV to Habitica', ['userId' => $userId]);
				$result = $this->habiticaService->syncCalDAVTasksToHabitica($userId);
				$response['caldav_to_habitica'] = [
					'created' => $result['created'],
					'failed' => $result['failed'],
					'skipped' => $result['skipped'],
					'results' => $result['results'],
				];
			}

			// Sync Habitica to CalDAV
			if ($direction === 'both' || $direction === 'habitica-to-caldav') {
				$this->logger->info('Syncing Habitica to CalDAV', ['userId' => $userId]);
				$result = $this->habiticaService->syncHabiticaTasksToCalDAV($userId);
				$response['habitica_to_caldav'] = [
					'created' => $result['created'],
					'updated' => $result['updated'],
					'failed' => $result['failed'],
					'skipped' => $result['skipped'],
					'results' => $result['results'],
				];
			}

			$this->logger->info('Sync completed', [
				'userId' => $userId,
				'direction' => $direction,
			]);

			return new DataResponse($response);
		} catch (\Exception $e) {
			$this->logger->error('Sync failed', [
				'userId' => $userId,
				'direction' => $direction,
				'error' => $e->getMessage(),
			]);

			return new DataResponse([
				'success' => false,
				'error' => $e->getMessage(),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
