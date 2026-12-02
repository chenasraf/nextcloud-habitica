<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * The fields a Nextcloud task and a Habitica To-Do share, in one shape both sides convert to.
 */
final readonly class TaskFields {
	public function __construct(
		public string $title,
		public string $notes = '',
	) {
	}

	/**
	 * Per-field fingerprints, so a later sync can tell which side changed which field.
	 *
	 * @return array<string, string>
	 */
	public function hashes(): array {
		return [
			'title' => hash('xxh128', $this->title),
			'notes' => hash('xxh128', $this->notes),
		];
	}
}
