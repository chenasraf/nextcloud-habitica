<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Db;

use OCA\Habitica\Util\Json;
use OCP\AppFramework\Db\Entity;

/**
 * The record that one Nextcloud task and one Habitica task are the same thing, or that one Subtask
 * and one Checklist Item are.
 *
 * @method string|null getParentId()
 * @method void setParentId(?string $parentId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getCalendarId()
 * @method void setCalendarId(int $calendarId)
 * @method string getObjectUri()
 * @method void setObjectUri(string $objectUri)
 * @method string|null getTaskUid()
 * @method void setTaskUid(?string $taskUid)
 * @method string getHabiticaId()
 * @method void setHabiticaId(string $habiticaId)
 * @method string|null getHabiticaType()
 * @method void setHabiticaType(?string $habiticaType)
 * @method string|null getBaseline()
 * @method void setBaseline(?string $baseline)
 * @method string|null getAppReminder()
 * @method void setAppReminder(?string $appReminder)
 * @method string|null getCompletion()
 * @method void setCompletion(?string $completion)
 * @method int getSyncedAt()
 * @method void setSyncedAt(int $syncedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Link extends Entity {
	public const TYPE_TODO = 'todo';
	public const TYPE_CHECKLIST_ITEM = 'checklist_item';
	public const TYPE_DAILY = 'daily';

	protected string $userId = '';
	protected int $calendarId = 0;
	protected string $objectUri = '';
	protected ?string $taskUid = null;
	protected string $habiticaId = '';
	protected ?string $habiticaType = self::TYPE_TODO;
	protected ?string $baseline = null;
	/** The reminder moment the app added to the To-Do at the task's due time, if any */
	protected ?string $appReminder = null;
	/** For a Checklist Item, the Habitica ID of its To-Do */
	protected ?string $parentId = null;
	/** For a Daily, see {@see dailyState()} */
	protected ?string $completion = null;
	protected int $syncedAt = 0;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('calendarId', 'integer');
		$this->addType('syncedAt', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function isChecklistItem(): bool {
		return $this->habiticaType === self::TYPE_CHECKLIST_ITEM;
	}

	public function isDaily(): bool {
		return $this->habiticaType === self::TYPE_DAILY;
	}

	/**
	 * Where a Daily Link's pair stands: the Habitica Day the Daily was last completed for, the days
	 * that completion moved the task's occurrence from and to, the Habitica Day a Held Completion
	 * awaits, the occurrence last noted as missed, whether an Approximate Schedule was noted, and
	 * the task's occurrences as last seen, so a later sync can tell a client ticked one off.
	 *
	 * @return array{day: string|null, from: string|null, to: string|null, held: string|null, missed: string|null, approximate: bool, seen: array{current: string|null, override: string|null, done: bool}|null}
	 */
	public function dailyState(): array {
		$decoded = Json::asArray(json_decode($this->completion ?? '', true));
		return [
			'day' => Json::stringAt($decoded, 'day'),
			'from' => Json::stringAt($decoded, 'from'),
			'to' => Json::stringAt($decoded, 'to'),
			'held' => Json::stringAt($decoded, 'held'),
			'missed' => Json::stringAt($decoded, 'missed'),
			'approximate' => ($decoded['approx'] ?? false) === true,
			'seen' => isset($decoded['seen']) ? [
				'current' => Json::stringAt($decoded, 'cur'),
				'override' => Json::stringAt($decoded, 'over'),
				'done' => ($decoded['done'] ?? false) === true,
			] : null,
		];
	}

	/**
	 * @param array{day: string|null, from: string|null, to: string|null, held: string|null, missed: string|null, approximate: bool, seen: array{current: string|null, override: string|null, done: bool}|null} $state
	 */
	public function setDailyState(array $state): void {
		$seen = $state['seen'];
		// Compact keys: the column holds 255 characters.
		$stored = array_filter([
			'day' => $state['day'],
			'from' => $state['from'],
			'to' => $state['to'],
			'held' => $state['held'],
			'missed' => $state['missed'],
			'approx' => $state['approximate'] ? true : null,
			'seen' => $seen !== null ? true : null,
			'cur' => $seen['current'] ?? null,
			'over' => $seen['override'] ?? null,
			'done' => $seen !== null && $seen['done'] ? true : null,
		], fn (mixed $value): bool => $value !== null);
		$this->setCompletion($stored !== [] ? json_encode($stored, JSON_THROW_ON_ERROR) : null);
	}

	/**
	 * @return array<string, string> Field name => fingerprint
	 */
	public function baselineHashes(): array {
		if ($this->baseline === null) {
			return [];
		}
		$decoded = Json::asArray(json_decode($this->baseline, true));
		$hashes = [];
		foreach (array_keys($decoded) as $field) {
			$hash = Json::stringAt($decoded, (string)$field);
			if (is_string($field) && $hash !== null) {
				$hashes[$field] = $hash;
			}
		}
		return $hashes;
	}

	/**
	 * @param array<string, string> $hashes
	 */
	public function setBaselineHashes(array $hashes): void {
		$this->setBaseline(json_encode($hashes, JSON_THROW_ON_ERROR));
	}
}
