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
	 * @return array{ran: bool, created_in_habitica: int, created_in_nextcloud: int, moved: int, linked: int, failed: int, errors: list<string>}
	 */
	public function toArray(): array {
		return [
			'ran' => $this->ran,
			'created_in_habitica' => $this->createdInHabitica,
			'created_in_nextcloud' => $this->createdInNextcloud,
			'moved' => $this->moved,
			'linked' => $this->linked,
			'failed' => $this->failed,
			'errors' => $this->errors,
		];
	}
}
