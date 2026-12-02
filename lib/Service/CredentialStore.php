<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Habitica\Credentials;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Each user's Habitica credentials, kept in their own preferences with the API token encrypted.
 */
class CredentialStore {
	private const KEY_USER_ID = 'habitica_user_id';
	private const KEY_API_TOKEN = 'habitica_api_token';
	private const KEY_USERNAME = 'habitica_username';

	public function __construct(
		private IConfig $config,
		private IAppConfig $appConfig,
		private ICrypto $crypto,
		private LoggerInterface $logger,
	) {
	}

	public function get(string $uid): ?Credentials {
		$this->moveFromAppConfig($uid);

		$userId = $this->config->getUserValue($uid, Application::APP_ID, self::KEY_USER_ID);
		$encrypted = $this->config->getUserValue($uid, Application::APP_ID, self::KEY_API_TOKEN);
		if ($userId === '' || $encrypted === '') {
			return null;
		}

		try {
			$apiToken = $this->crypto->decrypt($encrypted);
		} catch (\Exception $e) {
			$this->logger->warning('Stored Habitica API token could not be decrypted', ['uid' => $uid, 'exception' => $e]);
			return null;
		}

		return $apiToken === '' ? null : new Credentials($userId, $apiToken);
	}

	public function getUsername(string $uid): ?string {
		$username = $this->config->getUserValue($uid, Application::APP_ID, self::KEY_USERNAME);
		return $username !== '' ? $username : null;
	}

	public function save(string $uid, Credentials $credentials, string $username): void {
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_USER_ID, $credentials->userId);
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_API_TOKEN, $this->crypto->encrypt($credentials->apiToken));
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_USERNAME, $username);
	}

	public function clear(string $uid): void {
		$this->config->deleteUserValue($uid, Application::APP_ID, self::KEY_USER_ID);
		$this->config->deleteUserValue($uid, Application::APP_ID, self::KEY_API_TOKEN);
		$this->config->deleteUserValue($uid, Application::APP_ID, self::KEY_USERNAME);
	}

	/**
	 * Earlier builds stored credentials app-wide under keys suffixed with the user ID.
	 */
	private function moveFromAppConfig(string $uid): void {
		$legacyUserIdKey = 'user_id-' . $uid;
		$legacyTokenKey = 'api_key-' . $uid;
		if (!$this->appConfig->hasKey(Application::APP_ID, $legacyUserIdKey)
			&& !$this->appConfig->hasKey(Application::APP_ID, $legacyTokenKey)) {
			return;
		}

		$userId = $this->appConfig->getValueString(Application::APP_ID, $legacyUserIdKey);
		$encrypted = $this->appConfig->getValueString(Application::APP_ID, $legacyTokenKey);
		if ($userId !== '' && $encrypted !== ''
			&& $this->config->getUserValue($uid, Application::APP_ID, self::KEY_USER_ID) === '') {
			$this->config->setUserValue($uid, Application::APP_ID, self::KEY_USER_ID, $userId);
			$this->config->setUserValue($uid, Application::APP_ID, self::KEY_API_TOKEN, $encrypted);
		}
		$this->appConfig->deleteKey(Application::APP_ID, $legacyUserIdKey);
		$this->appConfig->deleteKey(Application::APP_ID, $legacyTokenKey);
	}
}
