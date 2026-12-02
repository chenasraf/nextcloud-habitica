<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Listener;

/**
 * Applies the deletion rules as soon as a task in a Synced List is deleted or moved to the trash.
 *
 * @psalm-api
 */
class TaskRemovedListener extends TaskChangeListener {
	protected function removes(): bool {
		return true;
	}
}
