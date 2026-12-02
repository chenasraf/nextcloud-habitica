<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

/**
 * The Subtasks below the first level, written as a markdown checklist at the end of a To-Do's notes
 * (ADR 0006). Habitica checklists can't nest, so this is the only place they can go. The block is
 * recognised by its shape alone, a rule followed by nothing but checklist lines, so reading notes
 * back can tell it apart from what the person wrote.
 */
final class Outline {
	private const SEPARATOR = "\n\n---\n";
	private const LINE = '/^ *- \[[ x]\] /';

	/**
	 * @return array{notes: string, outline: string}
	 */
	public static function split(string $notes): array {
		// With no notes of its own, the outline starts the notes without the blank lines.
		$padded = str_starts_with($notes, ltrim(self::SEPARATOR)) ? "\n\n" . $notes : $notes;
		$at = strrpos($padded, self::SEPARATOR);
		if ($at === false) {
			return ['notes' => $notes, 'outline' => ''];
		}
		$outline = substr($padded, $at + strlen(self::SEPARATOR));
		foreach (explode("\n", $outline) as $line) {
			if (preg_match(self::LINE, $line) !== 1) {
				return ['notes' => $notes, 'outline' => ''];
			}
		}
		return ['notes' => substr($padded, 0, $at), 'outline' => $outline];
	}

	public static function join(string $notes, string $outline): string {
		return match (true) {
			$outline === '' => $notes,
			$notes === '' => ltrim(self::SEPARATOR) . $outline,
			default => $notes . self::SEPARATOR . $outline,
		};
	}

	public static function line(int $depth, bool $completed, string $title): string {
		return str_repeat('  ', $depth) . '- [' . ($completed ? 'x' : ' ') . '] ' . str_replace("\n", ' ', $title);
	}
}
