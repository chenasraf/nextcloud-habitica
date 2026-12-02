<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Util\Json;
use OCP\IConfig;

/**
 * The Habitica tags the app created for Categories. Only these are ever removed again; tags the
 * user made in Habitica are left alone.
 */
class CreatedTags {
	private const KEY = 'created_tags';

	public function __construct(
		private IConfig $config,
	) {
	}

	/**
	 * @return list<string>
	 */
	public function all(string $uid): array {
		$ids = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray(json_decode($this->config->getUserValue($uid, Application::APP_ID, self::KEY), true)) as $id) {
			if (is_string($id) && $id !== '') {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	public function add(string $uid, string $tagId): void {
		$this->store($uid, [...$this->all($uid), $tagId]);
	}

	public function remove(string $uid, string $tagId): void {
		$this->store($uid, array_values(array_filter($this->all($uid), fn (string $id): bool => $id !== $tagId)));
	}

	public function forget(string $uid): void {
		$this->config->deleteUserValue($uid, Application::APP_ID, self::KEY);
	}

	/**
	 * @param list<string> $ids
	 */
	private function store(string $uid, array $ids): void {
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY, json_encode(array_values(array_unique($ids)), JSON_THROW_ON_ERROR));
	}
}
