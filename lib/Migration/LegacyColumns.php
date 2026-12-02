<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Migration;

use OCA\Habitica\AppInfo\Application;

/**
 * Single source of truth for columns a later migration was supposed to drop but that schema drift
 * can leave behind.
 *
 * The mirror image of {@see ExpectedColumns}: when a migration is recorded as executed without
 * its `dropColumn()` actually reaching the database, the column lingers. Entities hydrate with
 * `SELECT *`, so a stray column the entity no longer declares makes
 * {@see \OCP\AppFramework\Db\Entity::fromRow()} throw on every request.
 *
 * Declaring the leftovers here lets `occ habitica:repair-schema` (via {@see SchemaRepairService})
 * drop them. Core's `occ db:add-missing-columns` only ever adds columns, so it cannot heal this.
 */
final class LegacyColumns {
	/**
	 * @return list<array{table: string, name: string}>
	 */
	public static function all(): array {
		return [];
	}

	/**
	 * @return array{table: string, name: string}
	 * @psalm-suppress UnusedMethod Used as entries are added to {@see all()}
	 */
	private static function col(string $table, string $name): array {
		return [
			'table' => Application::tableName($table),
			'name' => $name,
		];
	}
}
