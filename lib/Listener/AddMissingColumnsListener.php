<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Listener;

use OCA\Habitica\Migration\ExpectedColumns;
use OCP\DB\Events\AddMissingColumnsEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Declares columns that queries depend on, so schema drift shows up in the admin overview and can
 * be repaired with `occ db:add-missing-columns`.
 *
 * @template-implements IEventListener<Event|AddMissingColumnsEvent>
 * @psalm-api
 */
class AddMissingColumnsListener implements IEventListener {
	public function handle(Event $event): void {
		if (!($event instanceof AddMissingColumnsEvent)) {
			return;
		}

		foreach (ExpectedColumns::all() as $column) {
			$event->addMissingColumn(
				$column['table'],
				$column['name'],
				$column['type'],
				$column['options'],
			);
		}
	}
}
