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
 *
 * @psalm-type HabiticaStatus = array{
 *   connected: bool,
 *   username: string|null,
 *   synced_lists: int,
 *   pending_lists: int,
 *   last_sync_at: int|null,
 *   last_error: array{code: 'invalid_credentials'|'rate_limited'|'unreachable'|'failed', at: int}|null,
 *   webhook: 'registered'|'failing'|'missing'|null,
 * }
 *
 * @psalm-type HabiticaDelivery = array{
 *   at: int,
 *   outcome: 'synced'|'busy'|'failed',
 *   duration_ms: int,
 *   error: string|null,
 * }
 *
 * @psalm-type HabiticaWebhook = array{
 *   state: 'registered'|'failing'|'missing'|null,
 *   deliveries: list<HabiticaDelivery>,
 * }
 *
 * @psalm-type HabiticaQuestItem = array{
 *   name: string,
 *   have: int,
 *   need: int,
 * }
 *
 * @psalm-type HabiticaQuest = array{
 *   name: string,
 *   boss: array{name: string, hp: float, max_hp: float}|null,
 *   collect: list<HabiticaQuestItem>,
 * }
 *
 * @psalm-type HabiticaAvatarLayer = array{
 *   sprite: string,
 *   x: int,
 *   y: int,
 *   anchor: 'top'|'bottom',
 * }
 *
 * @psalm-type HabiticaAttribute = array{
 *   total: float,
 *   level: int,
 *   equipment: float,
 *   allocated: float,
 *   buffs: float,
 * }
 *
 * @psalm-type HabiticaCharacter = array{
 *   name: string,
 *   username: string|null,
 *   level: int,
 *   class: 'warrior'|'rogue'|'wizard'|'healer'|null,
 *   hp: float,
 *   max_hp: float,
 *   exp: float,
 *   to_next_level: float,
 *   mp: float|null,
 *   max_mp: float|null,
 *   gold: float,
 *   quest: HabiticaQuest|null,
 *   avatar: list<HabiticaAvatarLayer>,
 *   attributes: array{str: HabiticaAttribute, int: HabiticaAttribute, con: HabiticaAttribute, per: HabiticaAttribute}|null,
 * }
 *
 * @psalm-type HabiticaActivity = array{
 *   id: int,
 *   type: string,
 *   title: string,
 *   exp: float|null,
 *   gp: float|null,
 *   level_up: bool,
 *   at: int,
 * }
 *
 * @psalm-type HabiticaPreferences = array{
 *   due_time_reminder: bool,
 *   from_priority: list<string>,
 *   to_priority: array<string, int>,
 *   dailies: bool,
 *   move_missed: bool,
 *   note_missed: bool,
 * }
 *
 * @psalm-type HabiticaDailiesPreview = array{
 *   matched: list<HabiticaPreviewItem>,
 *   to_nextcloud: list<HabiticaPreviewItem>,
 *   to_habitica: list<HabiticaDailyPreviewItem>,
 *   replaced: list<HabiticaDailyPreviewItem>,
 *   never_due: list<string>,
 * }
 *
 * @psalm-type HabiticaDailyPreviewItem = array{
 *   title: string,
 *   list: string,
 *   approximate: bool,
 * }
 *
 * @psalm-type HabiticaPreviewItem = array{
 *   title: string,
 *   list: string,
 * }
 *
 * @psalm-type HabiticaSyncPreview = array{
 *   lists: list<string>,
 *   matched: list<HabiticaPreviewItem>,
 *   to_habitica: list<HabiticaPreviewItem>,
 *   to_nextcloud: list<HabiticaPreviewItem>,
 * }
 *
 * @psalm-type HabiticaSyncResult = array{
 *   ran: bool,
 *   created_in_habitica: int,
 *   created_in_nextcloud: int,
 *   moved: int,
 *   updated_in_habitica: int,
 *   updated_in_nextcloud: int,
 *   completed_in_habitica: int,
 *   deleted_in_habitica: int,
 *   deleted_in_nextcloud: int,
 *   unlinked: int,
 *   linked: int,
 *   failed: int,
 *   errors: list<string>,
 * }
 */
class ResponseDefinitions {
}
