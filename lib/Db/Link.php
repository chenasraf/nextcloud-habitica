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
	/** For a Daily, the last Habitica Day it was completed for and how that moved its task */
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
	 * @return array{day: string, from: string|null, to: string|null}|null The Habitica Day the Daily
	 *                                                                     was last completed for, and the days its task's occurrence moved from and to
	 */
	public function dailyCompletion(): ?array {
		$decoded = Json::asArray(json_decode($this->completion ?? '', true));
		$day = Json::stringAt($decoded, 'day');
		if ($day === null) {
			return null;
		}
		return ['day' => $day, 'from' => Json::stringAt($decoded, 'from'), 'to' => Json::stringAt($decoded, 'to')];
	}

	public function setDailyCompletion(?string $day, ?string $from = null, ?string $to = null): void {
		$this->setCompletion($day !== null ? json_encode(['day' => $day, 'from' => $from, 'to' => $to], JSON_THROW_ON_ERROR) : null);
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
