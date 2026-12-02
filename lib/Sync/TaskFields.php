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
	public const DUE = 'due';
	public const REMINDERS = 'reminders';
	public const DIFFICULTY = 'difficulty';
	public const CATEGORIES = 'categories';
	/** The Subtasks below the first level ({@see Outline}); only Nextcloud changes it */
	public const OUTLINE = 'outline';

	public const ALL = [self::TITLE, self::NOTES, self::COMPLETED, self::DUE, self::REMINDERS, self::DIFFICULTY, self::CATEGORIES, self::OUTLINE];

	/** @var list<string> */
	public array $reminders;
	/** @var list<string> */
	public array $categories;

	/**
	 * @param string|null $due The due day as "YYYY-MM-DD" in the user's time zone
	 * @param list<string> $reminders Reminder moments as UTC "YYYY-MM-DDTHH:MM:SSZ"
	 * @param string|null $difficulty One of {@see DifficultyMap::DIFFICULTIES}
	 * @param list<string> $categories Category names
	 * @param string $outline {@see Outline}
	 */
	public function __construct(
		public string $title,
		public string $notes = '',
		public bool $completed = false,
		public ?string $due = null,
		array $reminders = [],
		public ?string $difficulty = null,
		array $categories = [],
		public string $outline = '',
	) {
		$reminders = array_values(array_unique($reminders));
		sort($reminders);
		$this->reminders = $reminders;
		$categories = array_values(array_unique(array_filter(array_map('trim', $categories), fn (string $name): bool => $name !== '')));
		sort($categories);
		$this->categories = $categories;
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
			self::DUE => self::hash($this->due ?? ''),
			self::REMINDERS => self::hash(implode(',', $this->reminders)),
			self::DIFFICULTY => self::hash($this->difficulty ?? ''),
			self::CATEGORIES => self::hash(implode("\n", $this->categories)),
			self::OUTLINE => self::hash($this->outline),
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
			due: $field === self::DUE ? $source->due : $this->due,
			reminders: $field === self::REMINDERS ? $source->reminders : $this->reminders,
			difficulty: $field === self::DIFFICULTY ? $source->difficulty : $this->difficulty,
			categories: $field === self::CATEGORIES ? $source->categories : $this->categories,
			outline: $field === self::OUTLINE ? $source->outline : $this->outline,
		);
	}

	public function withOutline(string $outline): self {
		return $this->with(self::OUTLINE, new self('', outline: $outline));
	}

	private static function hash(string $value): string {
		return hash('xxh128', $value);
	}
}
