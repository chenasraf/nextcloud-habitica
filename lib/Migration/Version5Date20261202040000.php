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
 * The To-Do a Checklist Item's Link belongs to.
 *
 * @psalm-api
 */
class Version5Date20261202040000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable(Application::tableName('links'));
		if ($table->hasColumn('parent_id')) {
			return null;
		}
		$table->addColumn('parent_id', Types::STRING, ['notnull' => false, 'length' => 64]);
		return $schema;
	}
}
