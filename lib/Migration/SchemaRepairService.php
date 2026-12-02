<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Migration;

use OC\DB\Connection;
use OC\DB\SchemaWrapper;

/**
 * Recreates optional columns declared in {@see ExpectedColumns} that schema drift has left
 * missing, and drops the leftovers declared in {@see LegacyColumns}.
 *
 * Nextcloud records a migration as executed against the app's version even when one of its
 * `addColumn()` calls never reached the database. Because the migration is marked done it is
 * never re-run, so the column stays missing and every query that references it fails.
 *
 * This mirrors core's `occ db:add-missing-columns`, but also drops leftover columns, which core
 * has no equivalent for. It only ever adds nullable columns an earlier migration already intended
 * or drops columns a later migration already meant to remove, so it is safe to run repeatedly and
 * is a no-op once the schema is whole.
 */
class SchemaRepairService {
	public function __construct(
		private Connection $connection,
	) {
	}

	public function repair(bool $dryRun = false): SchemaRepairResult {
		$schema = new SchemaWrapper($this->connection);

		$added = [];
		$dropped = [];
		$missingTables = [];

		foreach (ExpectedColumns::all() as $column) {
			if (!$schema->hasTable($column['table'])) {
				if (!in_array($column['table'], $missingTables, true)) {
					$missingTables[] = $column['table'];
				}
				continue;
			}

			$table = $schema->getTable($column['table']);
			if ($table->hasColumn($column['name'])) {
				continue;
			}

			$table->addColumn($column['name'], $column['type'], $column['options']);
			$added[] = $column['table'] . '.' . $column['name'];
		}

		foreach (LegacyColumns::all() as $column) {
			if (!$schema->hasTable($column['table'])) {
				continue;
			}

			$table = $schema->getTable($column['table']);
			if (!$table->hasColumn($column['name'])) {
				continue;
			}

			$table->dropColumn($column['name']);
			$dropped[] = $column['table'] . '.' . $column['name'];
		}

		$sql = '';
		if ($added !== [] || $dropped !== []) {
			$result = $this->connection->migrateToSchema($schema->getWrappedSchema(), $dryRun);
			if ($dryRun && is_string($result)) {
				$sql = $result;
			}
		}

		return new SchemaRepairResult($added, $missingTables, $sql, $dryRun, $dropped);
	}
}
