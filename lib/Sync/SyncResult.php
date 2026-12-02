<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * What one sync pass did.
 */
final class SyncResult {
	public int $createdInHabitica = 0;
	public int $createdInNextcloud = 0;
	public int $moved = 0;
	public int $updatedInHabitica = 0;
	public int $updatedInNextcloud = 0;
	public int $completedInHabitica = 0;
	public int $deletedInHabitica = 0;
	public int $deletedInNextcloud = 0;
	public int $unlinked = 0;
	public int $linked = 0;
	public int $failed = 0;
	/** @var list<string> */
	public array $errors = [];

	public function __construct(
		public readonly bool $ran = true,
	) {
	}

	public static function alreadyRunning(): self {
		return new self(false);
	}

	public function fail(string $error): void {
		$this->failed++;
		$this->errors[] = $error;
	}

	/**
	 * @return array{ran: bool, created_in_habitica: int, created_in_nextcloud: int, moved: int, updated_in_habitica: int, updated_in_nextcloud: int, completed_in_habitica: int, deleted_in_habitica: int, deleted_in_nextcloud: int, unlinked: int, linked: int, failed: int, errors: list<string>}
	 */
	public function toArray(): array {
		return [
			'ran' => $this->ran,
			'created_in_habitica' => $this->createdInHabitica,
			'created_in_nextcloud' => $this->createdInNextcloud,
			'moved' => $this->moved,
			'updated_in_habitica' => $this->updatedInHabitica,
			'updated_in_nextcloud' => $this->updatedInNextcloud,
			'completed_in_habitica' => $this->completedInHabitica,
			'deleted_in_habitica' => $this->deletedInHabitica,
			'deleted_in_nextcloud' => $this->deletedInNextcloud,
			'unlinked' => $this->unlinked,
			'linked' => $this->linked,
			'failed' => $this->failed,
			'errors' => $this->errors,
		];
	}
}
