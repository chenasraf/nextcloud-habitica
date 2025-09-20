<?php

declare(strict_types=1);

namespace OCA\Habitica\Controller;

use OCA\Habitica\AppInfo;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\ICrypto;

final class ApiController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $config,
		private IL10N $l10n,
		private IUserSession $userSession,
		private ICrypto $crypto,
	) {
		parent::__construct($appName, $request);
		$this->config = $config;
		$this->l10n = $l10n;
		$this->userSession = $userSession;
		$this->crypto = $crypto;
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
	 *   user_id?: string|null,
	 *   api_key?: string|null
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
			'user_id' => $userId ?: null,
			// Return plaintext back to the caller (current user) so the UI can reflect it.
			'api_key' => $apiKey ?: null,
		]);
	}
}
