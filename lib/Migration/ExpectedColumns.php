<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Migration;

use OCA\Habitica\AppInfo\Application;

/**
 * Single source of truth for optional columns that queries depend on but that schema drift can
 * leave behind.
 *
 * When a migration is recorded as executed without its column actually landing, the app keeps
 * querying a column that isn't there and every affected request errors out. Declaring the
 * columns here lets both `occ db:add-missing-columns` (via
 * {@see \OCA\Habitica\Listener\AddMissingColumnsListener}) and `occ habitica:repair-schema` (via
 * {@see SchemaRepairService}) recreate them.
 *
 * Only nullable columns added to an existing table by a later migration belong here; columns
 * created together with their table are covered by {@see EnsureTablesRepairStep}.
 */
final class ExpectedColumns {
	/**
	 * @return list<array{table: string, name: string, type: string, options: array<string, mixed>}>
	 */
	public static function all(): array {
		return [];
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{table: string, name: string, type: string, options: array<string, mixed>}
	 * @psalm-suppress UnusedMethod Used as entries are added to {@see all()}
	 */
	private static function col(string $table, string $name, string $type, array $options): array {
		return [
			'table' => Application::tableName($table),
			'name' => $name,
			'type' => $type,
			'options' => $options,
		];
	}
}
