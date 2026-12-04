<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Habitica;

use OCA\Habitica\Habitica\Avatar;
use PHPUnit\Framework\TestCase;

class AvatarTest extends TestCase {
	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function user(array $overrides = []): array {
		return array_replace_recursive([
			'preferences' => [
				'hair' => ['color' => 'black', 'base' => 3, 'bangs' => 2, 'beard' => 0, 'mustache' => 0, 'flower' => 0],
				'skin' => 'f5a76e',
				'shirt' => 'black',
				'size' => 'broad',
				'chair' => 'none',
				'background' => '',
				'costume' => false,
				'sleep' => false,
			],
			'items' => [
				'gear' => [
					'equipped' => [
						'weapon' => 'weapon_wizard_6',
						'armor' => 'armor_special_2',
						'head' => 'head_special_pageHelm',
						'shield' => 'shield_base_0',
						'headAccessory' => 'headAccessory_base_0',
						'eyewear' => 'eyewear_base_0',
					],
					'costume' => [
						'weapon' => 'weapon_wizard_5',
						'armor' => 'armor_wizard_3',
						'head' => 'head_wizard_3',
						'body' => 'body_special_aetherAmulet',
					],
				],
				'currentPet' => '',
				'currentMount' => '',
			],
			'stats' => ['class' => 'wizard', 'buffs' => []],
		], $overrides);
	}

	/**
	 * @param list<array{sprite: string, x: int, y: int, anchor: string}> $layers
	 * @return list<string>
	 */
	private static function sprites(array $layers): array {
		return array_map(fn (array $layer): string => $layer['sprite'], $layers);
	}

	public function testDrawsTheCharacterInHabiticasOrder(): void {
		$layers = Avatar::layers(self::user());

		$this->assertSame([
			'skin_f5a76e.png',
			'broad_shirt_black.png',
			'head_0.png',
			'broad_armor_special_2.png',
			'hair_bangs_2_black.png',
			'hair_base_3_black.png',
			'head_special_pageHelm.png',
			'weapon_wizard_6.png',
		], self::sprites($layers));
		foreach ($layers as $layer) {
			$this->assertSame([24, 24, 'top'], [$layer['x'], $layer['y'], $layer['anchor']]);
		}
	}

	public function testWearsTheCostumeWhenItIsOn(): void {
		$sprites = self::sprites(Avatar::layers(self::user(['preferences' => ['costume' => true, 'size' => 'slim']])));

		$this->assertContains('slim_armor_wizard_3.png', $sprites);
		$this->assertContains('body_special_aetherAmulet.png', $sprites);
		$this->assertContains('weapon_wizard_5.png', $sprites);
		$this->assertNotContains('weapon_wizard_6.png', $sprites);
	}

	public function testRidesTheMountWithThePetInTheCorner(): void {
		$layers = Avatar::layers(self::user([
			'preferences' => ['background' => 'purple'],
			'items' => ['currentMount' => 'Gryphon-RoyalPurple', 'currentPet' => 'Spider-Shade'],
		]));

		$this->assertSame(['sprite' => 'background_purple.png', 'x' => 0, 'y' => 0, 'anchor' => 'top'], $layers[0]);
		$this->assertSame(['sprite' => 'Mount_Body_Gryphon-RoyalPurple.png', 'x' => 24, 'y' => 18, 'anchor' => 'top'], $layers[1]);
		$this->assertSame(['sprite' => 'skin_f5a76e.png', 'x' => 24, 'y' => 0, 'anchor' => 'top'], $layers[2]);
		$count = count($layers);
		$this->assertSame(['sprite' => 'Mount_Head_Gryphon-RoyalPurple.png', 'x' => 24, 'y' => 18, 'anchor' => 'top'], $layers[$count - 2]);
		$this->assertSame(['sprite' => 'Pet-Spider-Shade.png', 'x' => 0, 'y' => 0, 'anchor' => 'bottom'], $layers[$count - 1]);
	}

	public function testSitsLowerInAKangarooPouch(): void {
		$layers = Avatar::layers(self::user(['items' => ['currentMount' => 'Kangaroo-Base']]));

		$this->assertSame(24, $layers[1]['y']);
	}

	public function testSleepsWithClosedEyes(): void {
		$sprites = self::sprites(Avatar::layers(self::user(['preferences' => ['sleep' => true]])));

		$this->assertSame('skin_f5a76e_sleep.png', $sprites[0]);
		$this->assertSame('zzz.png', $sprites[count($sprites) - 1]);
	}

	public function testAVisualBuffReplacesTheCharacter(): void {
		$sprites = self::sprites(Avatar::layers(self::user([
			'preferences' => ['hair' => ['flower' => 4]],
			'stats' => ['buffs' => ['snowball' => true]],
		])));

		$this->assertSame(['avatar_snowball_wizard.png', 'hair_flower_4.png'], $sprites);
	}

	public function testSitsOnAChair(): void {
		$sprites = self::sprites(Avatar::layers(self::user(['preferences' => ['chair' => 'red']])));

		$this->assertSame('chair_red.png', $sprites[0]);
	}

	public function testNudgesAndRenamesBackerGear(): void {
		$layers = Avatar::layers(self::user(['items' => ['gear' => ['equipped' => ['head' => 'head_special_0', 'weapon' => 'weapon_special_critical']]]]));
		$byName = array_column($layers, null, 'sprite');

		$this->assertSame([21, 6], [$byName['BackerOnly-Equip-ShadeHelmet.gif']['x'], $byName['BackerOnly-Equip-ShadeHelmet.gif']['y']]);
		$this->assertSame([12, 36], [$byName['weapon_special_critical.gif']['x'], $byName['weapon_special_critical.gif']['y']]);
	}

	public function testLeavesOutWhatTheAccountDoesNotHave(): void {
		$this->assertSame(['head_0.png'], self::sprites(Avatar::layers([])));
	}

	public function testDropsNamesTheSpriteRouteWouldReject(): void {
		$sprites = self::sprites(Avatar::layers(self::user(['items' => ['currentPet' => '../../etc/passwd']])));

		$this->assertNotContains('Pet-../../etc/passwd.png', $sprites);
	}

	public function testSpriteFileNames(): void {
		$this->assertTrue(Avatar::isSpriteFile('Mount_Body_Gryphon-RoyalPurple.png'));
		$this->assertTrue(Avatar::isSpriteFile('BackerOnly-Equip-ShadeHelmet.gif'));
		$this->assertFalse(Avatar::isSpriteFile('../secret.png'));
		$this->assertFalse(Avatar::isSpriteFile('sprite.svg'));
		$this->assertFalse(Avatar::isSpriteFile('.png'));
		$this->assertFalse(Avatar::isSpriteFile('a b.png'));
	}
}
