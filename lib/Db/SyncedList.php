<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Nextcloud task list a user syncs with Habitica, and the List Tag that stands for it there.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getCalendarId()
 * @method void setCalendarId(int $calendarId)
 * @method string|null getListTagId()
 * @method void setListTagId(?string $listTagId)
 * @method string|null getListTagName()
 * @method void setListTagName(?string $listTagName)
 * @method bool|null getIsDefault()
 * @method void setIsDefault(bool $isDefault)
 * @method int|null getFirstSyncedAt()
 * @method void setFirstSyncedAt(?int $firstSyncedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class SyncedList extends Entity {
	protected string $userId = '';
	protected int $calendarId = 0;
	protected ?string $listTagId = null;
	protected ?string $listTagName = null;
	protected ?bool $isDefault = false;
	protected ?int $firstSyncedAt = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('calendarId', 'integer');
		$this->addType('isDefault', 'boolean');
		$this->addType('firstSyncedAt', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function isDefault(): bool {
		return $this->isDefault === true;
	}
}
