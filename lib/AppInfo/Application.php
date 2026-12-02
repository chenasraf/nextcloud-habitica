<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\AppInfo;

use OCA\Habitica\Listener\AddMissingColumnsListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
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
