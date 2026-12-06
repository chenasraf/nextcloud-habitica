<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Migration;

use OCA\Habitica\AppInfo\Application;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Post-migration health check that flags any missing table sync depends on.
 *
 * Runs on every `occ upgrade` and `occ maintenance:repair`, after migrations. A missing table
 * would otherwise make sync quietly do nothing; this surfaces a loud, actionable warning in the
 * occ output and the log instead.
 *
 * @psalm-api
 */
class EnsureTablesRepairStep implements IRepairStep {
	public function __construct(
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	public function getName(): string {
		return 'Verify Habitica tables exist';
	}

	public function run(IOutput $output): void {
		$missing = array_filter(
			[
				Application::tableName('synced_lists'),
				Application::tableName('links'),
				Application::tableName('activity'),
				Application::tableName('deliveries'),
			],
			fn (string $table): bool => !$this->db->tableExists($table),
		);

		if ($missing === []) {
			return;
		}

		$message = sprintf(
			'Habitica Sync tables are missing (%s). Tasks will not sync until this is fixed. '
			. 'Run "occ upgrade" (or "occ migrations:migrate habitica") to recreate them.',
			implode(', ', $missing),
		);
		$output->warning($message);
		$this->logger->error($message);
	}
}
