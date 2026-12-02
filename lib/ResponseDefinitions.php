<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica;

/**
 * @psalm-type HabiticaAccount = array{
 *   connected: bool,
 *   user_id: string|null,
 *   username: string|null,
 * }
 *
 * @psalm-type HabiticaTaskList = array{
 *   id: int,
 *   name: string,
 *   color: string|null,
 *   shared: bool,
 *   synced: bool,
 *   default: bool,
 * }
 */
class ResponseDefinitions {
}
