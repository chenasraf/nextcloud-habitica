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
 * The reminder the app itself adds to a To-Do at its task's due time, so it is never synced back.
 *
 * @psalm-api
 */
class Version3Date20261202020000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable(Application::tableName('links'));
		if ($table->hasColumn('app_reminder')) {
			return null;
		}
		$table->addColumn('app_reminder', Types::STRING, ['notnull' => false, 'length' => 32]);
		return $schema;
	}
}
