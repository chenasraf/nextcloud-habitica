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
 * The most recent webhook calls from Habitica, per user.
 *
 * @psalm-api
 */
class Version7Date20261206000000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$tableName = Application::tableName('deliveries');
		if ($schema->hasTable($tableName)) {
			return null;
		}

		$table = $schema->createTable($tableName);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('received_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
		$table->addColumn('outcome', Types::STRING, ['notnull' => true, 'length' => 16]);
		$table->addColumn('duration_ms', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$table->addColumn('error', Types::STRING, ['notnull' => false, 'length' => 255]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['user_id', 'received_at'], 'habitica_deliveries_user');

		return $schema;
	}
}
