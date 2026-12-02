<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * The fields a Nextcloud task and a Habitica To-Do share, in one shape both sides convert to.
 */
final readonly class TaskFields {
	public const TITLE = 'title';
	public const NOTES = 'notes';
	public const COMPLETED = 'completed';

	public function __construct(
		public string $title,
		public string $notes = '',
		public bool $completed = false,
	) {
	}

	/**
	 * Per-field fingerprints, so a later sync can tell which side changed which field.
	 *
	 * @return array<string, string>
	 */
	public function hashes(): array {
		return [
			self::TITLE => self::hash($this->title),
			self::NOTES => self::hash($this->notes),
			self::COMPLETED => self::hash($this->completed ? '1' : '0'),
		];
	}

	/**
	 * Fingerprint of a Baseline that predates a field, assuming both sides agreed on its default.
	 */
	public static function defaultHash(string $field): string {
		return (new self(''))->hashes()[$field];
	}

	public function with(string $field, self $source): self {
		return new self(
			title: $field === self::TITLE ? $source->title : $this->title,
			notes: $field === self::NOTES ? $source->notes : $this->notes,
			completed: $field === self::COMPLETED ? $source->completed : $this->completed,
		);
	}

	private static function hash(string $value): string {
		return hash('xxh128', $value);
	}
}
