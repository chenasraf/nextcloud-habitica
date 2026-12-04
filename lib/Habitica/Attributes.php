<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Habitica;

use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Util\Json;

/**
 * A character's strength, intelligence, constitution and perception, worked out the way Habitica
 * does (website/common/script/libs/statsComputed.js): the API only returns the allocated points
 * and buffs, and every client adds the rest itself.
 *
 * @psalm-import-type HabiticaAttribute from ResponseDefinitions
 * @psalm-type GearStats = array{str: float, int: float, con: float, per: float, klass: string|null, specialClass: string|null}
 */
final class Attributes {
	public const NAMES = ['str', 'int', 'con', 'per'];
	/** Levels past this give no more attribute points. */
	private const MAX_LEVEL = 100;

	/**
	 * @param array<array-key, mixed> $user The full Habitica user
	 * @param array<string, GearStats> $gear From {@see self::gearStats()}
	 * @return array{str: HabiticaAttribute, int: HabiticaAttribute, con: HabiticaAttribute, per: HabiticaAttribute}
	 */
	public static function of(array $user, array $gear): array {
		$stats = Json::asArray($user['stats'] ?? null);
		$buffs = Json::asArray($stats['buffs'] ?? null);
		$class = Json::stringAt($stats, 'class');
		$level = intdiv(min(Json::intAt($stats, 'lvl') ?? 1, self::MAX_LEVEL), 2);

		// What the character wears for show (the costume) gives nothing; equipped gear does.
		$equipped = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray(Json::asArray(Json::asArray($user['items'] ?? null)['gear'] ?? null)['equipped'] ?? null) as $key) {
			if (is_string($key) && isset($gear[$key])) {
				$equipped[] = $gear[$key];
			}
		}

		$attribute = static function (string $name) use ($stats, $buffs, $class, $level, $equipped): array {
			$equipment = 0.0;
			foreach ($equipped as $item) {
				// Gear made for the character's class counts twice.
				$matchesClass = $class !== null && ($item['klass'] === $class || $item['specialClass'] === $class);
				$equipment += self::stat($item, $name) * ($matchesClass ? 2.0 : 1.0);
			}
			$allocated = Json::numberAt($stats, $name) ?? 0.0;
			$buff = Json::numberAt($buffs, $name) ?? 0.0;
			return [
				'total' => (float)$level + $equipment + $allocated + $buff,
				'level' => $level,
				'equipment' => $equipment,
				'allocated' => $allocated,
				'buffs' => $buff,
			];
		};

		return [
			'str' => $attribute('str'),
			'int' => $attribute('int'),
			'con' => $attribute('con'),
			'per' => $attribute('per'),
		];
	}

	/**
	 * @param GearStats $item
	 */
	private static function stat(array $item, string $name): float {
		return match ($name) {
			'str' => $item['str'],
			'int' => $item['int'],
			'con' => $item['con'],
			default => $item['per'],
		};
	}

	/**
	 * Cut Habitica's gear content down to what the attributes need.
	 *
	 * @param array<array-key, mixed> $flat Gear by key, as the content route serves it
	 * @return array<string, GearStats>
	 */
	public static function gearStats(array $flat): array {
		$gear = [];
		/** @psalm-suppress MixedAssignment */
		foreach ($flat as $key => $item) {
			$item = Json::asArray($item);
			$gear[(string)$key] = [
				'str' => Json::numberAt($item, 'str') ?? 0.0,
				'int' => Json::numberAt($item, 'int') ?? 0.0,
				'con' => Json::numberAt($item, 'con') ?? 0.0,
				'per' => Json::numberAt($item, 'per') ?? 0.0,
				'klass' => Json::stringAt($item, 'klass'),
				'specialClass' => Json::stringAt($item, 'specialClass'),
			];
		}
		return $gear;
	}
}
