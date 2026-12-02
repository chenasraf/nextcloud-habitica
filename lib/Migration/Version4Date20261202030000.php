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
 * What sync did for each user, shown on their dashboard.
 *
 * @psalm-api
 */
class Version4Date20261202030000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$tableName = Application::tableName('activity');
		if ($schema->hasTable($tableName)) {
			return null;
		}

		$table = $schema->createTable($tableName);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 32]);
		$table->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('exp', Types::FLOAT, ['notnull' => false]);
		$table->addColumn('gp', Types::FLOAT, ['notnull' => false]);
		$table->addColumn('level_up', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['user_id', 'created_at'], 'habitica_activity_user');

		return $schema;
	}
}
