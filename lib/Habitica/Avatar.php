<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Habitica;

use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Util\Json;

/**
 * Which sprites make up a Habitica avatar and where each goes, in drawing order, following
 * Habitica's own web client (website/client/src/components/avatar.vue and its stylesheets).
 *
 * @psalm-import-type HabiticaAvatarLayer from ResponseDefinitions
 */
final class Avatar {
	public const WIDTH = 141;
	public const HEIGHT = 147;

	/** Character sprites are 90×90 and sit 24px in from the left. */
	private const CHARACTER_X = 24;
	/** Mount sprites leave room above the rider; Habitica pushes them 18px down. */
	private const MOUNT_Y = 18;

	/** Visual buffs replace the whole character; the class picks the variant. */
	private const VISUAL_BUFFS = [
		'snowball' => 'avatar_snowball_%s',
		'spookySparkles' => 'ghost',
		'shinySeed' => 'avatar_floral_%s',
		'seafoam' => 'seafoam_star',
	];

	/** Oversized backer and contributor gear that Habitica nudges into place. */
	private const NUDGES = [
		'head_special_0' => [-3, -18],
		'weapon_special_0' => [-3, -18],
		'weapon_special_1' => [-12, 0],
		'weapon_special_critical' => [-12, 12],
		'head_special_1' => [0, 3],
	];

	/** Sprites whose image is animated or named differently from the item. */
	private const FILES = [
		'weapon_special_critical' => 'weapon_special_critical.gif',
		'back_special_heroicAureole' => 'back_special_heroicAureole.gif',
		'head_special_0' => 'BackerOnly-Equip-ShadeHelmet.gif',
		'head_special_1' => 'ContributorOnly-Equip-CrystalHelmet.gif',
		'broad_armor_special_0' => 'BackerOnly-Equip-ShadeArmor.gif',
		'slim_armor_special_0' => 'BackerOnly-Equip-ShadeArmor.gif',
		'broad_armor_special_1' => 'ContributorOnly-Equip-CrystalArmor.gif',
		'slim_armor_special_1' => 'ContributorOnly-Equip-CrystalArmor.gif',
		'shield_special_0' => 'BackerOnly-Shield-TormentedSkull.gif',
		'weapon_special_0' => 'BackerOnly-Weapon-DarkSoulsBlade.gif',
		'Pet-Wolf-Cerberus' => 'BackerOnly-Pet-CerberusPup.gif',
		'broad_armor_special_ks2019' => 'BackerOnly-Equip-MythicGryphonArmor.gif',
		'slim_armor_special_ks2019' => 'BackerOnly-Equip-MythicGryphonArmor.gif',
		'eyewear_special_ks2019' => 'BackerOnly-Equip-MythicGryphonVisor.gif',
		'head_special_ks2019' => 'BackerOnly-Equip-MythicGryphonHelm.gif',
		'shield_special_ks2019' => 'BackerOnly-Equip-MythicGryphonShield.gif',
		'weapon_special_ks2019' => 'BackerOnly-Equip-MythicGryphonGlaive.gif',
		'Pet-Gryphon-Gryphatrice' => 'BackerOnly-Pet-Gryphatrice.gif',
		'Pet-Gryphatrice-Jubilant' => 'Pet-Gryphatrice-Jubilant.gif',
		'Mount_Head_Gryphon-Gryphatrice' => 'BackerOnly-Mount-Head-Gryphatrice.gif',
		'Mount_Body_Gryphon-Gryphatrice' => 'BackerOnly-Mount-Body-Gryphatrice.gif',
		'Mount_Head_Dragon-Hydra' => 'Mount_Head_Dragon-Hydra.gif',
		'Mount_Body_Dragon-Hydra' => 'Mount_Body_Dragon-Hydra.gif',
		'background_airship' => 'background_airship.gif',
		'background_clocktower' => 'background_clocktower.gif',
		'background_steamworks' => 'background_steamworks.gif',
	];

	/**
	 * A sprite file name is all the sprite route accepts.
	 */
	public static function isSpriteFile(string $file): bool {
		return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}\.(png|gif)$/', $file) === 1;
	}

	/**
	 * @param array<array-key, mixed> $user The full Habitica user
	 * @return list<HabiticaAvatarLayer>
	 */
	public static function layers(array $user): array {
		$preferences = Json::asArray($user['preferences'] ?? null);
		$items = Json::asArray($user['items'] ?? null);
		$stats = Json::asArray($user['stats'] ?? null);
		$hair = Json::asArray($preferences['hair'] ?? null);

		$wearsCostume = ($preferences['costume'] ?? false) === true;
		$gear = Json::asArray(Json::asArray($items['gear'] ?? null)[$wearsCostume ? 'costume' : 'equipped'] ?? null);
		$size = Json::stringAt($preferences, 'size') ?? 'broad';
		$asleep = ($preferences['sleep'] ?? false) === true;
		$mount = self::nonEmpty(Json::stringAt($items, 'currentMount'));
		$pet = self::nonEmpty(Json::stringAt($items, 'currentPet'));

		$characterY = 24;
		if ($mount !== null) {
			$characterY = str_contains($mount, 'Kangaroo') ? 24 : 0;
		}

		$layers = [];
		$add = static function (string $sprite, int $x, int $y, bool $fromBottom = false) use (&$layers): void {
			[$dx, $dy] = self::NUDGES[$sprite] ?? [0, 0];
			$layers[] = [
				'sprite' => self::FILES[$sprite] ?? $sprite . '.png',
				'x' => $x + $dx,
				'y' => $y + $dy,
				'anchor' => $fromBottom ? 'bottom' : 'top',
			];
		};
		$character = static function (?string $sprite) use ($add, $characterY): void {
			if ($sprite !== null) {
				$add($sprite, self::CHARACTER_X, $characterY);
			}
		};

		$background = self::nonEmpty(Json::stringAt($preferences, 'background'));
		if ($background !== null) {
			$add('background_' . $background, 0, 0);
		}
		if ($mount !== null) {
			$add('Mount_Body_' . $mount, self::CHARACTER_X, self::MOUNT_Y);
		}

		$buffs = Json::asArray($stats['buffs'] ?? null);
		$class = Json::stringAt($stats, 'class') ?? 'warrior';
		$buffed = false;
		foreach (self::VISUAL_BUFFS as $buff => $sprite) {
			if (($buffs[$buff] ?? false) === true) {
				$character(sprintf($sprite, $class));
				$buffed = true;
			}
		}

		$flower = self::hairPart($hair, 'flower', static fn (int $n): string => 'hair_flower_' . $n);
		if ($buffed) {
			$character($flower);
		} else {
			$chair = self::nonEmpty(Json::stringAt($preferences, 'chair'));
			if ($chair !== null) {
				$chair = str_starts_with($chair, 'chair_') ? $chair : 'chair_' . $chair;
				$character($chair === 'chair_none' ? null : $chair);
			}
			$character(self::gear($gear, 'back'));
			$skin = self::nonEmpty(Json::stringAt($preferences, 'skin'));
			$character($skin !== null ? 'skin_' . $skin . ($asleep ? '_sleep' : '') : null);
			$shirt = self::nonEmpty(Json::stringAt($preferences, 'shirt'));
			$character($shirt !== null ? $size . '_shirt_' . $shirt : null);
			$character('head_0');
			$armor = self::gear($gear, 'armor');
			$character($armor !== null ? $size . '_' . $armor : null);
			$character(self::gear($gear, 'back_collar'));

			$color = Json::stringAt($hair, 'color') ?? 'black';
			foreach (['bangs', 'base', 'mustache', 'beard'] as $part) {
				$character(self::hairPart($hair, $part, static fn (int $n): string => 'hair_' . $part . '_' . $n . '_' . $color));
			}

			foreach (['body', 'eyewear', 'head', 'headAccessory'] as $slot) {
				$character(self::gear($gear, $slot));
			}
			$character($flower);
			$character(self::gear($gear, 'shield'));
			$character(self::gear($gear, 'weapon'));
		}

		if ($asleep) {
			$character('zzz');
		}
		if ($mount !== null) {
			$add('Mount_Head_' . $mount, self::CHARACTER_X, self::MOUNT_Y);
		}
		if ($pet !== null) {
			$add('Pet-' . $pet, 0, 0, true);
		}

		/** @var list<HabiticaAvatarLayer> $valid Psalm loses the anchor literals through the by-reference list. */
		$valid = array_values(array_filter($layers, static fn (array $layer): bool => self::isSpriteFile($layer['sprite'])));
		return $valid;
	}

	/**
	 * An equipped item, unless the slot holds Habitica's empty placeholder ("…_base_0").
	 *
	 * @param array<array-key, mixed> $gear
	 */
	private static function gear(array $gear, string $slot): ?string {
		$item = self::nonEmpty(Json::stringAt($gear, $slot));
		return $item === null || str_ends_with($item, '_base_0') ? null : $item;
	}

	/**
	 * A hair part; style 0 means none.
	 *
	 * @param array<array-key, mixed> $hair
	 * @param callable(int): string $sprite
	 */
	private static function hairPart(array $hair, string $part, callable $sprite): ?string {
		$style = Json::intAt($hair, $part);
		return $style !== null && $style > 0 ? $sprite($style) : null;
	}

	private static function nonEmpty(?string $value): ?string {
		return $value === null || $value === '' ? null : $value;
	}
}
