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
 * The last completion of a Daily Link's Daily.
 *
 * @psalm-api
 */
class Version6Date20261205000000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable(Application::tableName('links'));
		if ($table->hasColumn('completion')) {
			return null;
		}
		$table->addColumn('completion', Types::STRING, ['notnull' => false, 'length' => 128]);
		return $schema;
	}
}
