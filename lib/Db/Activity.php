<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One thing sync did that the user can see, such as completing a To-Do and what it earned.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getType()
 * @method void setType(string $type)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method float|null getExp()
 * @method void setExp(?float $exp)
 * @method float|null getGp()
 * @method void setGp(?float $gp)
 * @method bool|null getLevelUp()
 * @method void setLevelUp(bool $levelUp)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Activity extends Entity {
	public const COMPLETED = 'completed';
	public const COMPLETED_FROM_HABITICA = 'completed_from_habitica';
	public const ADDED_TO_HABITICA = 'added_to_habitica';
	public const ADDED_FROM_HABITICA = 'added_from_habitica';
	public const REMOVED_FROM_HABITICA = 'removed_from_habitica';
	public const TRASHED = 'trashed';
	public const MOVED = 'moved';
	public const FAILED = 'failed';
	public const MISSED = 'missed';
	public const APPROXIMATED = 'approximated';
	public const BECAME_DAILY = 'became_daily';
	public const BECAME_TODO = 'became_todo';
	public const SERIES_ENDED = 'series_ended';

	protected string $userId = '';
	protected string $type = '';
	protected string $title = '';
	protected ?float $exp = null;
	protected ?float $gp = null;
	protected ?bool $levelUp = false;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('exp', 'float');
		$this->addType('gp', 'float');
		$this->addType('levelUp', 'boolean');
		$this->addType('createdAt', 'integer');
	}
}
