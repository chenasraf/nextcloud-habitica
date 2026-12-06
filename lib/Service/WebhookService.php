<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Db\DeliveryMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;

/**
 * The webhook each user's Habitica account calls when their tasks change, at a URL holding a
 * per-user secret token (ADR 0005). Only a webhook this server registered is ever changed or
 * removed: it is recognised by its URL pointing at this server.
 */
class WebhookService {
	public const STATE_REGISTERED = 'registered';
	public const STATE_FAILING = 'failing';
	public const STATE_MISSING = 'missing';

	private const KEY_TOKEN_HASH = 'webhook_token_hash';
	private const KEY_STATE = 'webhook_state';
	private const LABEL = 'Nextcloud task sync';
	private const ROUTE = 'habitica.webhook.receive';
	private const TOKEN_PLACEHOLDER = 'TOKEN';
	private const OPTIONS = ['created' => true, 'updated' => true, 'deleted' => true, 'scored' => true, 'checklistScored' => true];

	public function __construct(
		private HabiticaClient $habitica,
		private IConfig $config,
		private IURLGenerator $urlGenerator,
		private ISecureRandom $random,
		private ITimeFactory $timeFactory,
		private DeliveryMapper $deliveries,
	) {
	}

	/**
	 * Make sure the user's Habitica account calls this server: register the webhook when missing,
	 * re-enable it when Habitica switched it off, and record how it is doing.
	 *
	 * @return self::STATE_* The webhook's state afterwards
	 * @throws HabiticaException
	 */
	public function ensure(string $uid, Credentials $credentials): string {
		$ours = $this->find($credentials);
		$token = null;

		if ($ours === null || !$this->holdsCurrentToken($uid, Json::stringAt($ours, 'url') ?? '')) {
			$token = $this->newToken($uid);
		}

		if ($ours === null) {
			$this->habitica->createWebhook($credentials, [
				'url' => $this->url((string)$token),
				'label' => self::LABEL,
				'type' => 'taskActivity',
				'enabled' => true,
				'options' => self::OPTIONS,
			]);
			return $this->setState($uid, self::STATE_REGISTERED);
		}

		$changes = [];
		if ($token !== null) {
			$changes['url'] = $this->url($token);
		}
		if (($ours['enabled'] ?? true) !== true) {
			$changes['enabled'] = true;
		}
		$options = Json::asArray($ours['options'] ?? null);
		foreach (self::OPTIONS as $option => $on) {
			if (($options[$option] ?? false) !== $on) {
				$changes['options'] = self::OPTIONS;
			}
		}
		if ($changes !== []) {
			$this->habitica->updateWebhook($credentials, Json::stringAt($ours, 'id') ?? '', $changes);
		}

		$failing = $changes === [] && is_int($ours['failures'] ?? null) && $ours['failures'] > 0;
		return $this->setState($uid, $failing ? self::STATE_FAILING : self::STATE_REGISTERED);
	}

	/**
	 * Remove this server's webhook from the user's Habitica account and forget its token.
	 *
	 * @throws HabiticaException
	 */
	public function remove(string $uid, Credentials $credentials): void {
		$ours = $this->find($credentials);
		if ($ours !== null) {
			$this->habitica->deleteWebhook($credentials, Json::stringAt($ours, 'id') ?? '');
		}
		$this->forget($uid);
	}

	public function forget(string $uid): void {
		$this->deliveries->deleteForUser($uid);
		$this->config->deleteUserValue($uid, Application::APP_ID, self::KEY_TOKEN_HASH);
		$this->config->deleteUserValue($uid, Application::APP_ID, self::KEY_STATE);
	}

	/**
	 * @return self::STATE_*|null Null when the webhook was never set up
	 */
	public function state(string $uid): ?string {
		$state = Json::stringAt(Json::asArray(json_decode($this->config->getUserValue($uid, Application::APP_ID, self::KEY_STATE), true)), 'state');
		return match ($state) {
			self::STATE_REGISTERED, self::STATE_FAILING, self::STATE_MISSING => $state,
			default => null,
		};
	}

	/**
	 * @return self::STATE_*
	 */
	public function markMissing(string $uid): string {
		return $this->setState($uid, self::STATE_MISSING);
	}

	public function userForToken(string $token): ?string {
		if ($token === '') {
			return null;
		}
		$uids = $this->config->getUsersForUserValue(Application::APP_ID, self::KEY_TOKEN_HASH, self::hash($token));
		return count($uids) === 1 ? (string)$uids[0] : null;
	}

	/**
	 * @return array<array-key, mixed>|null
	 * @throws HabiticaException
	 */
	private function find(Credentials $credentials): ?array {
		$prefix = $this->url('');
		foreach ($this->habitica->listWebhooks($credentials) as $webhook) {
			if (str_starts_with(Json::stringAt($webhook, 'url') ?? '', $prefix)) {
				return $webhook;
			}
		}
		return null;
	}

	private function holdsCurrentToken(string $uid, string $url): bool {
		$token = substr($url, strlen($this->url('')));
		$stored = $this->config->getUserValue($uid, Application::APP_ID, self::KEY_TOKEN_HASH);
		return $token !== '' && $stored !== '' && hash_equals($stored, self::hash($token));
	}

	private function newToken(string $uid): string {
		$token = $this->random->generate(48, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_TOKEN_HASH, self::hash($token));
		return $token;
	}

	private function url(string $token): string {
		$url = $this->urlGenerator->linkToRouteAbsolute(self::ROUTE, ['token' => self::TOKEN_PLACEHOLDER]);
		return substr($url, 0, -strlen(self::TOKEN_PLACEHOLDER)) . $token;
	}

	/**
	 * @param self::STATE_* $state
	 * @return self::STATE_*
	 */
	private function setState(string $uid, string $state): string {
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_STATE, json_encode(['state' => $state, 'at' => $this->timeFactory->getTime()], JSON_THROW_ON_ERROR));
		return $state;
	}

	private static function hash(string $token): string {
		return hash('sha256', $token);
	}
}
