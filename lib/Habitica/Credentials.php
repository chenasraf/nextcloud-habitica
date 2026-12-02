<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Habitica;

final readonly class Credentials {
	public function __construct(
		public string $userId,
		public string $apiToken,
	) {
	}
}
