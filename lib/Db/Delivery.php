<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One webhook call from Habitica and how the sync it started went.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getReceivedAt()
 * @method void setReceivedAt(int $receivedAt)
 * @method string getOutcome()
 * @method void setOutcome(string $outcome)
 * @method int getDurationMs()
 * @method void setDurationMs(int $durationMs)
 * @method string|null getError()
 * @method void setError(?string $error)
 */
class Delivery extends Entity {
	public const SYNCED = 'synced';
	/** Another sync was running, which covers the change */
	public const BUSY = 'busy';
	public const FAILED = 'failed';

	protected string $userId = '';
	protected int $receivedAt = 0;
	protected string $outcome = '';
	protected int $durationMs = 0;
	protected ?string $error = null;

	public function __construct() {
		$this->addType('receivedAt', 'integer');
		$this->addType('durationMs', 'integer');
	}
}
