<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Util\Json;

/**
 * How a task's priority and a To-Do's difficulty translate into each other.
 *
 * Nextcloud priorities run 1 (highest) to 9, with 0 meaning none; Habitica has four difficulties.
 * Each priority maps to a difficulty, and each difficulty to the one priority written back, so the
 * mapping is lossy: priorities 2 to 4 all become Hard, and Hard comes back as 1. The Baseline
 * keeps a lossy round trip from rewriting a priority nobody changed.
 */
final readonly class DifficultyMap {
	public const TRIVIAL = 'trivial';
	public const EASY = 'easy';
	public const MEDIUM = 'medium';
	public const HARD = 'hard';
	public const DIFFICULTIES = [self::TRIVIAL, self::EASY, self::MEDIUM, self::HARD];

	/** Habitica's own numbers for each difficulty */
	private const HABITICA = [self::TRIVIAL => 0.1, self::EASY => 1.0, self::MEDIUM => 1.5, self::HARD => 2.0];

	public const DEFAULT_FROM_PRIORITY = [
		0 => self::TRIVIAL,
		1 => self::HARD, 2 => self::HARD, 3 => self::HARD, 4 => self::HARD,
		5 => self::MEDIUM,
		6 => self::EASY, 7 => self::EASY, 8 => self::EASY, 9 => self::EASY,
	];
	public const DEFAULT_TO_PRIORITY = [self::TRIVIAL => 0, self::EASY => 9, self::MEDIUM => 5, self::HARD => 1];

	/** @var array<int, string> */
	public array $fromPriority;
	/** @var array<string, int> */
	public array $toPriority;

	/**
	 * @param array<array-key, mixed> $fromPriority Overrides of {@see DEFAULT_FROM_PRIORITY}
	 * @param array<array-key, mixed> $toPriority Overrides of {@see DEFAULT_TO_PRIORITY}
	 */
	public function __construct(array $fromPriority = [], array $toPriority = []) {
		$from = [];
		foreach (self::DEFAULT_FROM_PRIORITY as $priority => $default) {
			$override = Json::stringAt($fromPriority, (string)$priority);
			$from[$priority] = $override !== null && in_array($override, self::DIFFICULTIES, true) ? $override : $default;
		}
		$to = [];
		foreach (self::DEFAULT_TO_PRIORITY as $difficulty => $default) {
			$override = Json::intAt($toPriority, $difficulty);
			$to[$difficulty] = $override !== null && $override >= 0 && $override <= 9 ? $override : $default;
		}
		$this->fromPriority = $from;
		$this->toPriority = $to;
	}

	public function difficultyForPriority(int $priority): string {
		return $this->fromPriority[$priority] ?? $this->fromPriority[0];
	}

	public function priorityForDifficulty(string $difficulty): int {
		return $this->toPriority[$difficulty] ?? 0;
	}

	public static function habiticaPriority(string $difficulty): float {
		return self::HABITICA[$difficulty] ?? self::HABITICA[self::EASY];
	}

	public static function fromHabiticaPriority(mixed $priority): string {
		if (!is_numeric($priority)) {
			return self::EASY;
		}
		$closest = self::EASY;
		$distance = INF;
		foreach (self::HABITICA as $difficulty => $value) {
			if (abs($value - (float)$priority) < $distance) {
				$distance = abs($value - (float)$priority);
				$closest = $difficulty;
			}
		}
		return $closest;
	}
}
