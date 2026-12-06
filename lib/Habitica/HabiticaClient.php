<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Habitica;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Talks to the Habitica v3 API on behalf of one Habitica account per call.
 */
class HabiticaClient {
	public const BASE_URL = 'https://habitica.com/api/v3/';

	/**
	 * Habitica asks third-party tools to identify themselves as "<author's user ID>-<tool name>".
	 */
	public const AUTHOR_ID = '5d4ecc1c-8fc0-4a24-bb7d-503e11586257';
	public const APP_NAME = 'habitica-nextcloud-sync';

	private const MAX_ATTEMPTS = 3;
	/** Longest single wait, so a misreported reset time can't stall a request indefinitely. */
	private const MAX_WAIT_SECONDS = 60;
	private const RATE_LIMIT_KEY_PREFIX = 'rate-limit-reset-';
	/**
	 * The content route serves all of Habitica's game data, about 3 MB, and only takes a list of
	 * sections to leave out, so asking for one section means naming all the others. A section
	 * Habitica adds later only makes the response bigger.
	 */
	private const CONTENT_SECTIONS = [
		'achievementReleaseDates', 'achievements', 'animalColorAchievements', 'animalSetAchievements',
		'appearances', 'armoire', 'audioThemes', 'backgrounds', 'backgroundsFlat', 'bundles', 'cardTypes',
		'categoryOptions', 'classes', 'dropEggs', 'dropHatchingPotions', 'eggs', 'events', 'faq', 'food', 'gear',
		'gearTypes', 'gems', 'gemsPromo', 'hatchingPotions', 'itemList', 'loginIncentives', 'mountInfo', 'mounts',
		'mystery', 'officialPinnedItems', 'petInfo', 'petSetCompleteAchievs', 'pets', 'potion',
		'premiumHatchingPotions', 'premiumMounts', 'premiumPets', 'questAchievementThresholds', 'questEggs',
		'questMounts', 'questPets', 'questSeriesAchievements', 'quests', 'questsByLevel', 'repeatingEvents',
		'special', 'specialMounts', 'specialPets', 'spells', 'stableAchievements', 'subscriptionBlocks',
		'tasksByCategory', 'timeTravelStable', 'userCanOwnQuestCategories', 'userDefaults', 'userDefaultsMobile',
		'wackyHatchingPotions', 'wackyPets',
	];

	private ICache $cache;
	private bool $impatient = false;
	private int $spacing = 0;
	private ?int $lastRequestAt = null;

	public function __construct(
		private IClientService $clientService,
		ICacheFactory $cacheFactory,
		private ITimeFactory $timeFactory,
		private Sleeper $sleeper,
		private LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed(Application::APP_ID);
	}

	/**
	 * A client that never waits: no pause for the rate limit and no retries. For work done while
	 * someone waits on the request, where giving up early and syncing later is better than stalling.
	 */
	public function withoutWaiting(): static {
		$client = clone $this;
		$client->impatient = true;
		return $client;
	}

	/**
	 * Leave at least this many seconds between requests, as Habitica asks of background scripts;
	 * 0 sends them as fast as the rate limit allows. The container shares one client, so this
	 * applies to every service using it until it is changed back.
	 */
	public function spaceRequests(int $seconds): void {
		$this->spacing = $seconds;
		$this->lastRequestAt = null;
	}

	/**
	 * @return array<array-key, mixed> The Habitica user, limited to the fields needed to identify it
	 * @throws HabiticaException
	 */
	public function getUser(Credentials $credentials): array {
		return Json::asArray($this->request($credentials, 'GET', 'user?userFields=auth.local.username,profile.name'));
	}

	/**
	 * Returns the account's display handle: its username, or its profile name when it has none.
	 *
	 * @throws HabiticaException
	 */
	public function getUsername(Credentials $credentials): string {
		$user = $this->getUser($credentials);
		return Json::stringAt($user, 'auth', 'local', 'username') ?? Json::stringAt($user, 'profile', 'name') ?? '';
	}

	/**
	 * The account's experience, gold and level.
	 *
	 * @return array<array-key, mixed>
	 * @throws HabiticaException
	 */
	public function getStats(Credentials $credentials): array {
		return Json::asArray(Json::asArray($this->request($credentials, 'GET', 'user?userFields=stats'))['stats'] ?? null);
	}

	/**
	 * The whole account. Only this form carries the stats Habitica derives (maximum health and
	 * mana, experience needed for the next level): it leaves them out once fields are picked.
	 *
	 * @return array<array-key, mixed>
	 * @throws HabiticaException
	 */
	public function getFullUser(Credentials $credentials): array {
		return Json::asArray($this->request($credentials, 'GET', 'user'));
	}

	/**
	 * @return array<array-key, mixed>|null The account's party, or null when it is in none
	 * @throws HabiticaException
	 */
	public function getParty(Credentials $credentials): ?array {
		try {
			return Json::asArray($this->request($credentials, 'GET', 'groups/party'));
		} catch (HabiticaException $e) {
			if ($e->getCode() === 404) {
				return null;
			}
			throw $e;
		}
	}

	/**
	 * Habitica's quests in the given language, by quest key.
	 *
	 * @return array<array-key, mixed>
	 * @throws HabiticaException
	 */
	public function listQuests(Credentials $credentials, string $language): array {
		return Json::asArray($this->contentSection($credentials, 'quests', $language)['quests'] ?? null);
	}

	/**
	 * Every piece of Habitica gear, by key, with the stats it gives (about 750 KB).
	 *
	 * @return array<array-key, mixed>
	 * @throws HabiticaException
	 */
	public function listGear(Credentials $credentials): array {
		// The gear section also holds the same items again, grouped by slot and class.
		$gear = Json::asArray($this->contentSection($credentials, 'gear', 'en', ['gear.tree'])['gear'] ?? null);
		return Json::asArray($gear['flat'] ?? null);
	}

	/**
	 * @param list<string> $alsoLeaveOut Parts of the section to drop, as "section.part"
	 * @return array<array-key, mixed>
	 * @throws HabiticaException
	 */
	private function contentSection(Credentials $credentials, string $section, string $language, array $alsoLeaveOut = []): array {
		$leaveOut = [...array_values(array_diff(self::CONTENT_SECTIONS, [$section])), ...$alsoLeaveOut];
		$path = 'content?language=' . rawurlencode($language) . '&filter=' . rawurlencode(implode(',', $leaveOut));
		return Json::asArray($this->request($credentials, 'GET', $path));
	}

	/**
	 * The account's Dailies.
	 *
	 * @return list<array<array-key, mixed>>
	 * @throws HabiticaException
	 */
	public function listDailies(Credentials $credentials): array {
		$dailies = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($this->request($credentials, 'GET', 'tasks/user?type=dailys')) as $daily) {
			if (is_array($daily) && Json::stringAt($daily, 'id') !== null) {
				$dailies[] = $daily;
			}
		}
		return $dailies;
	}

	/**
	 * What decides the account's Habitica Day: its time zone, the hour a new day starts and when
	 * Habitica's reset last ran.
	 *
	 * @return array{timezoneOffset: int, dayStart: int, lastCron: int|null} The offset in minutes
	 *                                                                       behind UTC, as JavaScript counts it
	 * @throws HabiticaException
	 */
	public function getDaySettings(Credentials $credentials): array {
		$user = Json::asArray($this->request($credentials, 'GET', 'user?userFields=preferences.timezoneOffset,preferences.dayStart,lastCron'));
		$preferences = Json::asArray($user['preferences'] ?? null);
		$lastCron = strtotime(Json::stringAt($user, 'lastCron') ?? '');
		return [
			'timezoneOffset' => Json::intAt($preferences, 'timezoneOffset') ?? 0,
			'dayStart' => Json::intAt($preferences, 'dayStart') ?? 0,
			'lastCron' => $lastCron !== false ? $lastCron : null,
		];
	}

	/**
	 * The account's open To-Dos.
	 *
	 * @return list<array<array-key, mixed>>
	 * @throws HabiticaException
	 */
	public function listTodos(Credentials $credentials): array {
		$todos = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($this->request($credentials, 'GET', 'tasks/user?type=todos')) as $todo) {
			if (is_array($todo) && Json::stringAt($todo, 'id') !== null) {
				$todos[] = $todo;
			}
		}
		return $todos;
	}

	/**
	 * The account's recently completed To-Dos; Habitica keeps the last 30.
	 *
	 * @return list<array<array-key, mixed>>
	 * @throws HabiticaException
	 */
	public function listCompletedTodos(Credentials $credentials): array {
		$todos = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($this->request($credentials, 'GET', 'tasks/user?type=completedTodos')) as $todo) {
			if (is_array($todo) && Json::stringAt($todo, 'id') !== null) {
				$todos[] = $todo;
			}
		}
		return $todos;
	}

	/**
	 * @return array<array-key, mixed>|null The To-Do, or null when Habitica has no such task
	 * @throws HabiticaException
	 */
	public function getTodo(Credentials $credentials, string $todoId): ?array {
		try {
			return Json::asArray($this->request($credentials, 'GET', 'tasks/' . rawurlencode($todoId)));
		} catch (HabiticaException $e) {
			if ($e->getCode() === 404) {
				return null;
			}
			throw $e;
		}
	}

	/**
	 * @throws HabiticaException
	 */
	public function deleteTodo(Credentials $credentials, string $todoId): void {
		try {
			$this->request($credentials, 'DELETE', 'tasks/' . rawurlencode($todoId));
		} catch (HabiticaException $e) {
			if ($e->getCode() !== 404) {
				throw $e;
			}
		}
	}

	/**
	 * @return array<array-key, mixed> The To-Do with the new item at the end of its checklist
	 * @throws HabiticaException
	 */
	public function addChecklistItem(Credentials $credentials, string $todoId, string $text): array {
		return Json::asArray($this->request($credentials, 'POST', 'tasks/' . rawurlencode($todoId) . '/checklist', ['text' => $text]));
	}

	/**
	 * @throws HabiticaException
	 */
	public function renameChecklistItem(Credentials $credentials, string $todoId, string $itemId, string $text): void {
		$this->request($credentials, 'PUT', 'tasks/' . rawurlencode($todoId) . '/checklist/' . rawurlencode($itemId), ['text' => $text]);
	}

	/**
	 * Tick the item off, or untick it when it is ticked.
	 *
	 * @throws HabiticaException
	 */
	public function toggleChecklistItem(Credentials $credentials, string $todoId, string $itemId): void {
		$this->request($credentials, 'POST', 'tasks/' . rawurlencode($todoId) . '/checklist/' . rawurlencode($itemId) . '/score', []);
	}

	/**
	 * @throws HabiticaException
	 */
	public function deleteChecklistItem(Credentials $credentials, string $todoId, string $itemId): void {
		try {
			$this->request($credentials, 'DELETE', 'tasks/' . rawurlencode($todoId) . '/checklist/' . rawurlencode($itemId));
		} catch (HabiticaException $e) {
			if ($e->getCode() !== 404) {
				throw $e;
			}
		}
	}

	/**
	 * @param array<string, mixed> $changes
	 * @throws HabiticaException
	 */
	public function updateTodo(Credentials $credentials, string $todoId, array $changes): void {
		$this->request($credentials, 'PUT', 'tasks/' . rawurlencode($todoId), $changes);
	}

	/**
	 * Score a To-Do up (complete it) or down (reopen it).
	 *
	 * @return array<array-key, mixed> The score result: the stat changes and what was dropped
	 * @throws HabiticaException
	 */
	public function scoreTodo(Credentials $credentials, string $todoId, bool $up): array {
		return Json::asArray($this->request($credentials, 'POST', 'tasks/' . rawurlencode($todoId) . '/score/' . ($up ? 'up' : 'down'), []));
	}

	/**
	 * Tick a Daily off for the current Habitica Day.
	 *
	 * @return array<array-key, mixed> The score result: the stat changes and what was dropped
	 * @throws HabiticaException
	 */
	public function scoreDaily(Credentials $credentials, string $dailyId): array {
		return Json::asArray($this->request($credentials, 'POST', 'tasks/' . rawurlencode($dailyId) . '/score/up', []));
	}

	/**
	 * @param array<string, mixed> $todo
	 * @return array<array-key, mixed> The created To-Do
	 * @throws HabiticaException
	 */
	public function createTodo(Credentials $credentials, array $todo): array {
		$created = Json::asArray($this->request($credentials, 'POST', 'tasks/user', $todo));
		if (Json::stringAt($created, 'id') === null) {
			throw new HabiticaException('Habitica did not return the new To-Do', 0);
		}
		return $created;
	}

	/**
	 * @param array<string, mixed> $daily
	 * @return array<array-key, mixed> The created Daily
	 * @throws HabiticaException
	 */
	public function createDaily(Credentials $credentials, array $daily): array {
		$created = Json::asArray($this->request($credentials, 'POST', 'tasks/user', ['type' => 'daily'] + $daily));
		if (Json::stringAt($created, 'id') === null) {
			throw new HabiticaException('Habitica did not return the new Daily', 0);
		}
		return $created;
	}

	/**
	 * @param array<string, mixed> $changes
	 * @throws HabiticaException
	 */
	public function updateDaily(Credentials $credentials, string $dailyId, array $changes): void {
		$this->request($credentials, 'PUT', 'tasks/' . rawurlencode($dailyId), $changes);
	}

	/**
	 * @throws HabiticaException
	 */
	public function deleteDaily(Credentials $credentials, string $dailyId): void {
		$this->deleteTodo($credentials, $dailyId);
	}

	/**
	 * @return list<array<array-key, mixed>>
	 * @throws HabiticaException
	 */
	public function listWebhooks(Credentials $credentials): array {
		$webhooks = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($this->request($credentials, 'GET', 'user/webhook')) as $webhook) {
			if (is_array($webhook) && Json::stringAt($webhook, 'id') !== null) {
				$webhooks[] = $webhook;
			}
		}
		return $webhooks;
	}

	/**
	 * @param array<string, mixed> $webhook
	 * @throws HabiticaException
	 */
	public function createWebhook(Credentials $credentials, array $webhook): void {
		$this->request($credentials, 'POST', 'user/webhook', $webhook);
	}

	/**
	 * @param array<string, mixed> $changes
	 * @throws HabiticaException
	 */
	public function updateWebhook(Credentials $credentials, string $webhookId, array $changes): void {
		$this->request($credentials, 'PUT', 'user/webhook/' . rawurlencode($webhookId), $changes);
	}

	/**
	 * @throws HabiticaException
	 */
	public function deleteWebhook(Credentials $credentials, string $webhookId): void {
		$this->request($credentials, 'DELETE', 'user/webhook/' . rawurlencode($webhookId));
	}

	/**
	 * @return list<array{id: string, name: string}>
	 * @throws HabiticaException
	 */
	public function listTags(Credentials $credentials): array {
		$tags = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($this->request($credentials, 'GET', 'tags')) as $tag) {
			$tag = Json::asArray($tag);
			$id = Json::stringAt($tag, 'id');
			if ($id !== null) {
				$tags[] = ['id' => $id, 'name' => Json::stringAt($tag, 'name') ?? ''];
			}
		}
		return $tags;
	}

	/**
	 * @return string The new tag's ID
	 * @throws HabiticaException
	 */
	public function createTag(Credentials $credentials, string $name): string {
		$tag = Json::asArray($this->request($credentials, 'POST', 'tags', ['name' => $name]));
		return Json::stringAt($tag, 'id') ?? throw new HabiticaException('Habitica did not return the new tag', 0);
	}

	/**
	 * @throws HabiticaException
	 */
	public function deleteTag(Credentials $credentials, string $tagId): void {
		$this->request($credentials, 'DELETE', 'tags/' . rawurlencode($tagId));
	}

	/**
	 * @throws HabiticaException
	 */
	public function renameTag(Credentials $credentials, string $tagId, string $name): void {
		$this->request($credentials, 'PUT', 'tags/' . rawurlencode($tagId), ['name' => $name]);
	}

	/**
	 * Sends a request and returns the `data` member of Habitica's response envelope.
	 *
	 * @param array<array-key, mixed>|null $body JSON body for POST/PUT
	 * @throws HabiticaException
	 */
	public function request(Credentials $credentials, string $method, string $path, ?array $body = null): mixed {
		$method = strtoupper($method);
		$options = [
			'http_errors' => false,
			'timeout' => 30,
			'headers' => [
				'x-api-user' => $credentials->userId,
				'x-api-key' => $credentials->apiToken,
				'x-client' => self::AUTHOR_ID . '-' . self::APP_NAME,
				'Accept' => 'application/json',
			],
		];
		if ($body !== null) {
			$options['headers']['Content-Type'] = 'application/json';
			$options['body'] = json_encode($body, JSON_THROW_ON_ERROR);
		}

		$lastError = null;
		$attempts = $this->impatient ? 1 : self::MAX_ATTEMPTS;
		for ($attempt = 1; $attempt <= $attempts; $attempt++) {
			$this->waitForSpacing();
			$this->waitForRateLimit($credentials->userId);

			try {
				$response = $this->clientService->newClient()->request($method, self::BASE_URL . $path, $options);
			} catch (\Exception $e) {
				$this->lastRequestAt = $this->timeFactory->getTime();
				$this->logger->warning('Habitica request failed', ['path' => $path, 'attempt' => $attempt, 'exception' => $e]);
				$lastError = new HabiticaException('Habitica could not be reached', 0, $e);
				$this->backOff($attempt);
				continue;
			}

			$this->lastRequestAt = $this->timeFactory->getTime();
			$this->recordRateLimit($credentials->userId, $response);
			$status = $response->getStatusCode();
			$decoded = $this->decode($response);

			if ($status >= 200 && $status < 300) {
				return $decoded['data'] ?? null;
			}

			$message = $this->errorMessage($decoded, $status);
			if ($status === 401) {
				throw new InvalidCredentialsException($message, $status);
			}
			if ($status === 429) {
				$lastError = new HabiticaException($message, $status);
				if (!$this->impatient) {
					$this->sleeper->sleep($this->retryAfter($response));
				}
				continue;
			}
			if ($status >= 500) {
				$lastError = new HabiticaException($message, $status);
				$this->backOff($attempt);
				continue;
			}
			throw new HabiticaException($message, $status);
		}

		throw $lastError ?? new HabiticaException('Habitica could not be reached', 0);
	}

	private function waitForSpacing(): void {
		if ($this->impatient || $this->spacing <= 0 || $this->lastRequestAt === null) {
			return;
		}
		$wait = $this->lastRequestAt + $this->spacing - $this->timeFactory->getTime();
		if ($wait > 0) {
			$this->sleeper->sleep($wait);
		}
	}

	/**
	 * @throws HabiticaException When the limit is used up and this client doesn't wait
	 */
	private function waitForRateLimit(string $habiticaUserId): void {
		$resetAt = $this->cache->get(self::RATE_LIMIT_KEY_PREFIX . $habiticaUserId);
		if (!is_int($resetAt)) {
			return;
		}
		$wait = $resetAt - $this->timeFactory->getTime();
		if ($wait > 0) {
			if ($this->impatient) {
				throw new HabiticaException('Habitica rate limit reached', 429);
			}
			$this->sleeper->sleep(min($wait, self::MAX_WAIT_SECONDS));
		}
		$this->cache->remove(self::RATE_LIMIT_KEY_PREFIX . $habiticaUserId);
	}

	private function recordRateLimit(string $habiticaUserId, IResponse $response): void {
		$remaining = $response->getHeader('X-RateLimit-Remaining');
		if ($remaining === '' || (int)$remaining > 0) {
			return;
		}
		$resetAt = strtotime($response->getHeader('X-RateLimit-Reset'));
		if ($resetAt === false) {
			$resetAt = $this->timeFactory->getTime() + self::MAX_WAIT_SECONDS;
		}
		$ttl = max(1, $resetAt - $this->timeFactory->getTime());
		$this->cache->set(self::RATE_LIMIT_KEY_PREFIX . $habiticaUserId, $resetAt, $ttl);
	}

	private function retryAfter(IResponse $response): int {
		$header = $response->getHeader('Retry-After');
		$seconds = is_numeric($header) ? (int)ceil((float)$header) : self::MAX_WAIT_SECONDS;
		return max(1, min($seconds, self::MAX_WAIT_SECONDS));
	}

	private function backOff(int $attempt): void {
		if (!$this->impatient && $attempt < self::MAX_ATTEMPTS) {
			$this->sleeper->sleep(1 << ($attempt - 1));
		}
	}

	/**
	 * @return array<array-key, mixed>
	 */
	private function decode(IResponse $response): array {
		$body = $response->getBody();
		if (!is_string($body) || $body === '') {
			return [];
		}
		return Json::asArray(json_decode($body, true));
	}

	/**
	 * @param array<array-key, mixed> $decoded
	 */
	private function errorMessage(array $decoded, int $status): string {
		return Json::stringAt($decoded, 'message') ?? 'Habitica returned HTTP ' . $status;
	}
}
