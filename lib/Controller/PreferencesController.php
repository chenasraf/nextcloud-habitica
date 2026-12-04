<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Service\UserPreferences;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * @psalm-api
 * @psalm-import-type HabiticaPreferences from ResponseDefinitions
 */
final class PreferencesController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private UserPreferences $preferences,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get how the current user's tasks map onto Habitica
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaPreferences, array{}>
	 *
	 * 200: Preferences returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/preferences')]
	#[NoAdminRequired]
	public function show(): DataResponse {
		return new DataResponse($this->current());
	}

	/**
	 * Change how the current user's tasks map onto Habitica
	 *
	 * @param bool|null $due_time_reminder Add a Habitica reminder at a task's due time when it has none
	 * @param list<string>|null $from_priority Habitica difficulty for each Nextcloud priority from 0 (none) to 9
	 * @param array<string, int>|null $to_priority Nextcloud priority written for each Habitica difficulty, 0 meaning none
	 * @return DataResponse<Http::STATUS_OK, HabiticaPreferences, array{}>
	 *
	 * 200: Preferences saved
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/preferences')]
	#[NoAdminRequired]
	public function update(?bool $due_time_reminder = null, ?array $from_priority = null, ?array $to_priority = null): DataResponse {
		$uid = $this->requireUser();
		if ($due_time_reminder !== null) {
			$this->preferences->setDueTimeReminder($uid, $due_time_reminder);
		}
		if ($from_priority !== null || $to_priority !== null) {
			$current = $this->preferences->difficultyMap($uid);
			$this->preferences->setDifficultyMap(
				$uid,
				$from_priority ?? $current->fromPriority,
				$to_priority ?? $current->toPriority,
			);
		}
		return new DataResponse($this->current());
	}

	/**
	 * @return HabiticaPreferences
	 */
	private function current(): array {
		$uid = $this->requireUser();
		$map = $this->preferences->difficultyMap($uid);
		return [
			'due_time_reminder' => $this->preferences->dueTimeReminder($uid),
			'from_priority' => array_values($map->fromPriority),
			'to_priority' => $map->toPriority,
			'dailies' => $this->preferences->dailies($uid),
		];
	}

	private function requireUser(): string {
		if ($this->userId === null) {
			throw new OCSException('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		return $this->userId;
	}
}
