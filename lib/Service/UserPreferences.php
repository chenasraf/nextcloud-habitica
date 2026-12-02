<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\AppInfo\Application;
use OCP\IConfig;

/**
 * Per-user choices about how tasks map onto Habitica, plus the time zone days are read in.
 */
class UserPreferences {
	private const KEY_DUE_TIME_REMINDER = 'due_time_reminder';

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
}
