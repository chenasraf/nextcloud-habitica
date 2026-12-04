<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Habitica\Attributes;
use OCA\Habitica\Habitica\Avatar;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Util\Json;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The connected Habitica character as the dashboard shows it: stats, attributes, avatar and the
 * party's quest. Kept for a few minutes so opening the dashboard does not spend the account's
 * rate limit.
 *
 * @psalm-import-type HabiticaCharacter from ResponseDefinitions
 * @psalm-import-type HabiticaQuest from ResponseDefinitions
 * @psalm-import-type HabiticaAttribute from ResponseDefinitions
 * @psalm-import-type GearStats from Attributes
 */
class CharacterService {
	public const CACHE_SECONDS = 300;
	/** Quests and gear only change with Habitica releases. */
	public const CONTENT_CACHE_SECONDS = 7 * 24 * 60 * 60;
	private const CLASSES = ['warrior', 'rogue', 'wizard', 'healer'];

	private ICache $cache;

	public function __construct(
		private CredentialStore $credentials,
		private HabiticaClient $habitica,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed(Application::APP_ID . '-character');
	}

	/**
	 * @return HabiticaCharacter
	 * @throws NotConnectedException
	 * @throws HabiticaException
	 */
	public function get(string $uid): array {
		$credentials = $this->credentials->get($uid);
		if ($credentials === null) {
			throw new NotConnectedException();
		}
		$key = self::key($uid, $credentials);
		/** @psalm-suppress MixedAssignment */
		$cached = $this->cache->get($key);
		if (is_array($cached)) {
			/** @var HabiticaCharacter $cached */
			return $cached;
		}

		// Someone is waiting on the page: better to fail now than to sit out the rate limit.
		$habitica = $this->habitica->withoutWaiting();
		$user = $habitica->getFullUser($credentials);
		$complete = true;
		$quest = self::extra(fn () => $this->quest($habitica, $credentials, $user), $complete);
		$attributes = self::extra(fn () => Attributes::of($user, $this->gear($habitica, $credentials)), $complete);

		$character = self::character($user, $quest, $attributes);
		if ($complete) {
			$this->cache->set($key, $character, self::CACHE_SECONDS);
		}
		return $character;
	}

	/**
	 * A part of the character that can be left out when Habitica fails to provide it. Leaving it
	 * out marks the character incomplete, so it isn't kept and the next load tries again.
	 *
	 * @template T
	 * @param callable(): T $load
	 * @param-out bool $complete
	 * @return T|null
	 * @throws InvalidCredentialsException
	 */
	private static function extra(callable $load, bool &$complete): mixed {
		try {
			return $load();
		} catch (InvalidCredentialsException $e) {
			throw $e;
		} catch (HabiticaException) {
			$complete = false;
			return null;
		}
	}

	/**
	 * Drop the kept character, after something changed its stats.
	 */
	public function forget(string $uid): void {
		$credentials = $this->credentials->get($uid);
		if ($credentials !== null) {
			$this->cache->remove(self::key($uid, $credentials));
		}
	}

	private static function key(string $uid, Credentials $credentials): string {
		return 'character-' . $uid . '-' . $credentials->userId;
	}

	/**
	 * @param array<array-key, mixed> $user
	 * @param HabiticaQuest|null $quest
	 * @param array{str: HabiticaAttribute, int: HabiticaAttribute, con: HabiticaAttribute, per: HabiticaAttribute}|null $attributes
	 * @return HabiticaCharacter
	 */
	private static function character(array $user, ?array $quest, ?array $attributes): array {
		$stats = Json::asArray($user['stats'] ?? null);
		$number = static fn (string $key): float => Json::numberAt($stats, $key) ?? 0.0;

		// Below level 10, or with classes turned off, there is no class and no mana.
		$flags = Json::asArray($user['flags'] ?? null);
		$preferences = Json::asArray($user['preferences'] ?? null);
		$class = Json::stringAt($stats, 'class');
		$hasClass = ($flags['classSelected'] ?? false) === true
			&& ($preferences['disableClasses'] ?? false) !== true
			&& in_array($class, self::CLASSES, true);

		$username = Json::stringAt($user, 'auth', 'local', 'username');
		return [
			'name' => Json::stringAt($user, 'profile', 'name') ?? $username ?? '',
			'username' => $username,
			'level' => Json::intAt($stats, 'lvl') ?? 1,
			'class' => $hasClass ? $class : null,
			'hp' => $number('hp'),
			'max_hp' => $number('maxHealth'),
			'exp' => $number('exp'),
			'to_next_level' => $number('toNextLevel'),
			'mp' => $hasClass ? $number('mp') : null,
			'max_mp' => $hasClass ? $number('maxMP') : null,
			'gold' => $number('gp'),
			'quest' => $quest,
			'avatar' => Avatar::layers($user),
			'attributes' => $attributes,
		];
	}

	/**
	 * Every gear item's stats and class, kept for a week: gear only changes with Habitica releases.
	 *
	 * @return array<string, GearStats>
	 * @throws HabiticaException
	 */
	private function gear(HabiticaClient $habitica, Credentials $credentials): array {
		/** @psalm-suppress MixedAssignment */
		$cached = $this->cache->get('gear');
		if (is_array($cached)) {
			/** @var array<string, GearStats> $cached */
			return $cached;
		}
		$gear = Attributes::gearStats($habitica->listGear($credentials));
		$this->cache->set('gear', $gear, self::CONTENT_CACHE_SECONDS);
		return $gear;
	}

	/**
	 * The party's running quest, or null when there is no party or no quest under way.
	 *
	 * @param array<array-key, mixed> $user
	 * @return HabiticaQuest|null
	 * @throws HabiticaException
	 */
	private function quest(HabiticaClient $habitica, Credentials $credentials, array $user): ?array {
		if (Json::stringAt($user, 'party', '_id') === null) {
			return null;
		}
		$party = $habitica->getParty($credentials);
		$quest = Json::asArray($party['quest'] ?? null);
		$key = Json::stringAt($quest, 'key');
		if ($key === null || ($quest['active'] ?? false) !== true) {
			return null;
		}

		$language = Json::stringAt($user, 'preferences', 'language') ?? 'en';
		$content = $this->quests($habitica, $credentials, $language)[$key] ?? null;
		if ($content === null) {
			return null;
		}

		$progress = Json::asArray($quest['progress'] ?? null);
		$boss = null;
		if ($content['boss'] !== null) {
			$boss = [
				'name' => $content['boss']['name'],
				'hp' => Json::numberAt($progress, 'hp') ?? $content['boss']['hp'],
				'max_hp' => $content['boss']['hp'],
			];
		}
		$collected = Json::asArray($progress['collect'] ?? null);
		$collect = [];
		foreach ($content['collect'] as $itemKey => $item) {
			$collect[] = ['name' => $item['name'], 'have' => Json::intAt($collected, (string)$itemKey) ?? 0, 'need' => $item['count']];
		}

		return ['name' => $content['name'], 'boss' => $boss, 'collect' => $collect];
	}

	/**
	 * What the dashboard needs of each quest, by key, in one language.
	 *
	 * @return array<string, array{name: string, boss: array{name: string, hp: float}|null, collect: array<string, array{name: string, count: int}>}>
	 * @throws HabiticaException
	 */
	private function quests(HabiticaClient $habitica, Credentials $credentials, string $language): array {
		$key = 'quests-' . $language;
		/** @psalm-suppress MixedAssignment */
		$cached = $this->cache->get($key);
		if (is_array($cached)) {
			/** @var array<string, array{name: string, boss: array{name: string, hp: float}|null, collect: array<string, array{name: string, count: int}>}> $cached */
			return $cached;
		}

		$quests = [];
		/** @psalm-suppress MixedAssignment */
		foreach ($habitica->listQuests($credentials, $language) as $questKey => $quest) {
			$quest = Json::asArray($quest);
			$name = Json::stringAt($quest, 'text');
			if ($name === null) {
				continue;
			}
			$bossData = Json::asArray($quest['boss'] ?? null);
			$bossName = Json::stringAt($bossData, 'name');
			$bossHp = Json::numberAt($bossData, 'hp');
			$collect = [];
			/** @psalm-suppress MixedAssignment */
			foreach (Json::asArray($quest['collect'] ?? null) as $itemKey => $item) {
				$item = Json::asArray($item);
				$collect[(string)$itemKey] = [
					'name' => Json::stringAt($item, 'text') ?? (string)$itemKey,
					'count' => Json::intAt($item, 'count') ?? 0,
				];
			}
			$quests[(string)$questKey] = [
				'name' => $name,
				'boss' => $bossName !== null && $bossHp !== null ? ['name' => $bossName, 'hp' => $bossHp] : null,
				'collect' => $collect,
			];
		}

		$this->cache->set($key, $quests, self::CONTENT_CACHE_SECONDS);
		return $quests;
	}
}
