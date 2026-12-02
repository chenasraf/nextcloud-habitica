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
 * Task lists each user syncs with Habitica.
 *
 * @psalm-api
 */
class Version1Date20261202000000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$tableName = Application::tableName('synced_lists');
		if ($schema->hasTable($tableName)) {
			return null;
		}

		$table = $schema->createTable($tableName);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('calendar_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$table->addColumn('list_tag_id', Types::STRING, ['notnull' => false, 'length' => 64]);
		$table->addColumn('list_tag_name', Types::STRING, ['notnull' => false, 'length' => 255]);
		$table->addColumn('is_default', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$table->addColumn('first_synced_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['user_id', 'calendar_id'], 'habitica_synced_user_cal');
		$table->addIndex(['calendar_id'], 'habitica_synced_cal');

		return $schema;
	}
}
