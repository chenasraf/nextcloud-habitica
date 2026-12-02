<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Habitica;

/**
 * A request to Habitica failed. The code is the HTTP status, or 0 when Habitica could not be reached.
 */
class HabiticaException extends \RuntimeException {
}
