<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Migration;

use Closure;
use OCA\Habitica\AppInfo\Application;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Links between a Nextcloud task and its Habitica counterpart.
 *
 * @psalm-api
 */
class Version2Date20261202010000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$tableName = Application::tableName('links');
		if ($schema->hasTable($tableName)) {
			return null;
		}

		$table = $schema->createTable($tableName);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('calendar_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$table->addColumn('object_uri', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('task_uid', Types::STRING, ['notnull' => false, 'length' => 255]);
		$table->addColumn('habitica_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		// The Habitica task type, so Dailies can be linked alongside To-Dos.
		$table->addColumn('habitica_type', Types::STRING, ['notnull' => false, 'length' => 16, 'default' => 'todo']);
		// Per-field fingerprint as of the last successful sync, JSON-encoded.
		$table->addColumn('baseline', Types::TEXT, ['notnull' => false]);
		$table->addColumn('synced_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['calendar_id', 'object_uri'], 'habitica_links_object');
		$table->addUniqueIndex(['user_id', 'habitica_id'], 'habitica_links_remote');

		return $schema;
	}
}
