<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Sync\DifficultyMap;
use OCA\Habitica\Util\Json;
use OCP\IConfig;

/**
 * Per-user choices about how tasks map onto Habitica, plus the time zone days are read in.
 */
class UserPreferences {
	private const KEY_DUE_TIME_REMINDER = 'due_time_reminder';
	private const KEY_DIFFICULTY_MAP = 'difficulty_map';
	private const KEY_DAILIES = 'dailies';
	private const KEY_MOVE_MISSED = 'move_missed';
	private const KEY_NOTE_MISSED = 'note_missed';

	public function __construct(
		private IConfig $config,
	) {
	}

	/**
	 * The user's time zone as their browser last reported it; due days are read and written in it.
	 * Background syncs have no browser, so the stored one is all there is.
	 */
	public function timezone(string $uid): \DateTimeZone {
		foreach ([
			$this->config->getUserValue($uid, 'core', 'timezone'),
			$this->config->getSystemValueString('default_timezone', 'UTC'),
		] as $name) {
			if ($name !== '' && in_array($name, \DateTimeZone::listIdentifiers(), true)) {
				return new \DateTimeZone($name);
			}
		}
		return new \DateTimeZone('UTC');
	}

	/**
	 * Whether a task due at a time of day, with no reminders of its own, gets a Habitica reminder
	 * at that time.
	 */
	public function dueTimeReminder(string $uid): bool {
		return $this->config->getUserValue($uid, Application::APP_ID, self::KEY_DUE_TIME_REMINDER) === '1';
	}

	public function setDueTimeReminder(string $uid, bool $enabled): void {
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_DUE_TIME_REMINDER, $enabled ? '1' : '0');
	}

	/**
	 * Whether Dailies sync with Recurring Tasks. Off until the user turns it on and confirms the review.
	 */
	public function dailies(string $uid): bool {
		return $this->config->getUserValue($uid, Application::APP_ID, self::KEY_DAILIES) === '1';
	}

	public function setDailies(string $uid, bool $enabled): void {
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_DAILIES, $enabled ? '1' : '0');
	}

	/**
	 * Whether a Recurring Task whose Daily Habitica's reset counted as missed moves on to its next
	 * occurrence, rather than staying open on the missed one.
	 */
	public function moveMissed(string $uid): bool {
		return $this->config->getUserValue($uid, Application::APP_ID, self::KEY_MOVE_MISSED) !== '0';
	}

	public function setMoveMissed(string $uid, bool $enabled): void {
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_MOVE_MISSED, $enabled ? '1' : '0');
	}

	/**
	 * Whether a Daily Habitica's reset counted as missed shows in the activity feed.
	 */
	public function noteMissed(string $uid): bool {
		return $this->config->getUserValue($uid, Application::APP_ID, self::KEY_NOTE_MISSED) !== '0';
	}

	public function setNoteMissed(string $uid, bool $enabled): void {
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_NOTE_MISSED, $enabled ? '1' : '0');
	}

	public function difficultyMap(string $uid): DifficultyMap {
		$stored = Json::asArray(json_decode($this->config->getUserValue($uid, Application::APP_ID, self::KEY_DIFFICULTY_MAP), true));
		return new DifficultyMap(Json::asArray($stored['from_priority'] ?? null), Json::asArray($stored['to_priority'] ?? null));
	}

	/**
	 * @param array<array-key, mixed> $fromPriority Difficulty for each priority, 0 meaning none
	 * @param array<array-key, mixed> $toPriority Priority written back for each difficulty
	 */
	public function setDifficultyMap(string $uid, array $fromPriority, array $toPriority): DifficultyMap {
		$map = new DifficultyMap($fromPriority, $toPriority);
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY_DIFFICULTY_MAP, json_encode([
			'from_priority' => $map->fromPriority,
			'to_priority' => $map->toPriority,
		], JSON_THROW_ON_ERROR));
		return $map;
	}
}
