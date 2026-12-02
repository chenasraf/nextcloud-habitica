<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Db;

use OCA\Habitica\Util\Json;
use OCP\AppFramework\Db\Entity;

/**
 * The record that one Nextcloud task and one Habitica task are the same thing.
 *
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
 * @method int getSyncedAt()
 * @method void setSyncedAt(int $syncedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Link extends Entity {
	public const TYPE_TODO = 'todo';

	protected string $userId = '';
	protected int $calendarId = 0;
	protected string $objectUri = '';
	protected ?string $taskUid = null;
	protected string $habiticaId = '';
	protected ?string $habiticaType = self::TYPE_TODO;
	protected ?string $baseline = null;
	/** The reminder moment the app added to the To-Do at the task's due time, if any */
	protected ?string $appReminder = null;
	protected int $syncedAt = 0;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('calendarId', 'integer');
		$this->addType('syncedAt', 'integer');
		$this->addType('createdAt', 'integer');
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
