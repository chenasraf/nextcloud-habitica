<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Habitica;

class Sleeper {
	public function sleep(int $seconds): void {
		if ($seconds > 0) {
			sleep($seconds);
		}
	}
}
