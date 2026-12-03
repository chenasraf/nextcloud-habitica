<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\AppInfo;

use OCA\DAV\Events\CalendarObjectCreatedEvent as DavCalendarObjectCreatedEvent;
use OCA\DAV\Events\CalendarObjectDeletedEvent as DavCalendarObjectDeletedEvent;
use OCA\DAV\Events\CalendarObjectMovedToTrashEvent as DavCalendarObjectMovedToTrashEvent;
use OCA\DAV\Events\CalendarObjectRestoredEvent as DavCalendarObjectRestoredEvent;
use OCA\DAV\Events\CalendarObjectUpdatedEvent as DavCalendarObjectUpdatedEvent;
use OCA\Habitica\Listener\AddMissingColumnsListener;
use OCA\Habitica\Listener\TaskChangeListener;
use OCA\Habitica\Listener\TaskRemovedListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Calendar\Events\CalendarObjectCreatedEvent;
use OCP\Calendar\Events\CalendarObjectDeletedEvent;
use OCP\Calendar\Events\CalendarObjectMovedToTrashEvent;
use OCP\Calendar\Events\CalendarObjectRestoredEvent;
use OCP\Calendar\Events\CalendarObjectUpdatedEvent;
use OCP\DB\Events\AddMissingColumnsEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'habitica';
	public const DIST_DIR = '../dist';
	public const JS_DIR = self::DIST_DIR . '/js';
	public const CSS_DIR = self::DIST_DIR . '/css';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(AddMissingColumnsEvent::class, AddMissingColumnsListener::class);

		// Servers with the OCP calendar events (32 onwards) also fire the dav app's own ones for every
		// change; listening to both would push each edit twice.
		$ocpCalendarEvents = class_exists(CalendarObjectCreatedEvent::class)
			&& class_exists(CalendarObjectUpdatedEvent::class)
			&& class_exists(CalendarObjectDeletedEvent::class)
			&& class_exists(CalendarObjectMovedToTrashEvent::class)
			&& class_exists(CalendarObjectRestoredEvent::class);
		if ($ocpCalendarEvents) {
			$this->registerOcpCalendarListeners($context);
		} else {
			$context->registerEventListener(DavCalendarObjectCreatedEvent::class, TaskChangeListener::class);
			$context->registerEventListener(DavCalendarObjectUpdatedEvent::class, TaskChangeListener::class);
			$context->registerEventListener(DavCalendarObjectRestoredEvent::class, TaskChangeListener::class);
			$context->registerEventListener(DavCalendarObjectDeletedEvent::class, TaskRemovedListener::class);
			$context->registerEventListener(DavCalendarObjectMovedToTrashEvent::class, TaskRemovedListener::class);
		}
	}

	/**
	 * Only called once register() has checked the classes exist; the stubs of older servers lack them.
	 *
	 * @psalm-suppress UndefinedClass, MixedArgument, InvalidArgument
	 */
	private function registerOcpCalendarListeners(IRegistrationContext $context): void {
		$context->registerEventListener(CalendarObjectCreatedEvent::class, TaskChangeListener::class);
		$context->registerEventListener(CalendarObjectUpdatedEvent::class, TaskChangeListener::class);
		$context->registerEventListener(CalendarObjectRestoredEvent::class, TaskChangeListener::class);
		$context->registerEventListener(CalendarObjectDeletedEvent::class, TaskRemovedListener::class);
		$context->registerEventListener(CalendarObjectMovedToTrashEvent::class, TaskRemovedListener::class);
	}

	public function boot(IBootContext $context): void {
	}

	/**
	 * Helper to parse Vite Manifest
	 */
	public static function getViteEntryScript(string $entryName): string {
		$jsDir = realpath(__DIR__ . '/../' . Application::JS_DIR);
		if ($jsDir === false) {
			return '';
		}
		$manifestPath = dirname($jsDir) . '/.vite/manifest.json';

		if (!file_exists($manifestPath)) {
			return '';
		}

		$raw = file_get_contents($manifestPath);
		if ($raw === false) {
			return '';
		}
		$manifest = json_decode($raw, true);
		if (!is_array($manifest)) {
			return '';
		}

		$entry = $manifest[$entryName] ?? null;
		if (!is_array($entry)) {
			return '';
		}
		$manifestFile = $entry['file'] ?? null;
		if (!is_string($manifestFile)) {
			return '';
		}
		$fullPath = dirname($jsDir) . '/' . $manifestFile;

		if (!file_exists($fullPath)) {
			return '';
		}

		return pathinfo($manifestFile, PATHINFO_FILENAME);
	}

	public static function tableName(string $table): string {
		return self::APP_ID . '_' . $table;
	}
}
