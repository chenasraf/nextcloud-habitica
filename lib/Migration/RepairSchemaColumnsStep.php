<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Migration;

use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Post-migration self-heal for drifted optional columns.
 *
 * Runs on every `occ upgrade` and `occ maintenance:repair`, after migrations. When the schema is
 * already whole it is a silent no-op.
 *
 * @psalm-api
 */
class RepairSchemaColumnsStep implements IRepairStep {
	public function __construct(
		private SchemaRepairService $repair,
		private LoggerInterface $logger,
	) {
	}

	public function getName(): string {
		return 'Repair missing Habitica columns';
	}

	public function run(IOutput $output): void {
		$result = $this->repair->repair();

		if (!$result->madeChanges()) {
			return;
		}

		$parts = [];
		if ($result->added !== []) {
			$parts[] = 'restored missing column(s) ' . implode(', ', $result->added);
		}
		if ($result->dropped !== []) {
			$parts[] = 'dropped leftover column(s) ' . implode(', ', $result->dropped);
		}

		$message = 'Habitica Sync: ' . implode('; ', $parts) . '. See "occ habitica:repair-schema".';
		$output->info($message);
		$this->logger->warning($message);
	}
}
