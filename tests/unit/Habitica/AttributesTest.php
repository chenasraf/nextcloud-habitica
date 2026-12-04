<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Habitica;

use OCA\Habitica\Habitica\Attributes;
use PHPUnit\Framework\TestCase;

class AttributesTest extends TestCase {
	/**
	 * The live account's gear, as Habitica's content describes it.
	 */
	private static function gear(): array {
		return Attributes::gearStats([
			'weapon_wizard_6' => ['klass' => 'wizard', 'specialClass' => null, 'str' => 0, 'int' => 18, 'con' => 0, 'per' => 10],
			'armor_special_2' => ['klass' => 'special', 'specialClass' => null, 'str' => 0, 'int' => 25, 'con' => 25, 'per' => 0],
			'head_special_pageHelm' => ['klass' => 'special', 'specialClass' => null, 'str' => 0, 'int' => 0, 'con' => 0, 'per' => 16],
			'back_special_aetherCloak' => ['klass' => 'special', 'specialClass' => null, 'str' => 0, 'int' => 0, 'con' => 0, 'per' => 10],
			'shield_special_rogue' => ['klass' => 'special', 'specialClass' => 'rogue', 'str' => 4, 'int' => 0, 'con' => 0, 'per' => 0],
			'weapon_warrior_1' => ['klass' => 'warrior', 'str' => 3],
		]);
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private static function user(array $overrides = []): array {
		return array_replace_recursive([
			'stats' => [
				'lvl' => 75, 'class' => 'wizard', 'str' => 2, 'int' => 32, 'con' => 14, 'per' => 27,
				'buffs' => ['str' => 0, 'int' => 0, 'con' => 0, 'per' => 0],
			],
			'items' => ['gear' => [
				'equipped' => [
					'weapon' => 'weapon_wizard_6',
					'armor' => 'armor_special_2',
					'head' => 'head_special_pageHelm',
					'back' => 'back_special_aetherCloak',
					'shield' => 'shield_base_0',
				],
				'costume' => ['weapon' => 'weapon_warrior_1'],
			]],
		], $overrides);
	}

	public function testMatchesHabiticasStatsPage(): void {
		$this->assertSame([
			'str' => ['total' => 39.0, 'level' => 37, 'equipment' => 0.0, 'allocated' => 2.0, 'buffs' => 0.0],
			'int' => ['total' => 130.0, 'level' => 37, 'equipment' => 61.0, 'allocated' => 32.0, 'buffs' => 0.0],
			'con' => ['total' => 76.0, 'level' => 37, 'equipment' => 25.0, 'allocated' => 14.0, 'buffs' => 0.0],
			'per' => ['total' => 110.0, 'level' => 37, 'equipment' => 46.0, 'allocated' => 27.0, 'buffs' => 0.0],
		], Attributes::of(self::user(), self::gear()));
	}

	public function testClassGearCountsTwiceOnlyForItsClass(): void {
		$warrior = Attributes::of(self::user(['stats' => ['class' => 'warrior']]), self::gear());

		$this->assertSame(43.0, $warrior['int']['equipment']);
		$this->assertSame(36.0, $warrior['per']['equipment']);
	}

	public function testSpecialGearCountsTwiceForTheClassItWasMadeFor(): void {
		$user = self::user(['stats' => ['class' => 'rogue'], 'items' => ['gear' => ['equipped' => ['shield' => 'shield_special_rogue']]]]);

		$this->assertSame(8.0, Attributes::of($user, self::gear())['str']['equipment']);
	}

	public function testLevelsPastOneHundredGiveNoMore(): void {
		$this->assertSame(50, Attributes::of(self::user(['stats' => ['lvl' => 180]]), self::gear())['str']['level']);
		$this->assertSame(0, Attributes::of(self::user(['stats' => ['lvl' => 1]]), self::gear())['str']['level']);
	}

	public function testAddsBuffs(): void {
		$attributes = Attributes::of(self::user(['stats' => ['buffs' => ['con' => 12.5]]]), self::gear());

		$this->assertSame(12.5, $attributes['con']['buffs']);
		$this->assertSame(88.5, $attributes['con']['total']);
	}

	public function testCountsEquippedGearNotTheCostume(): void {
		$this->assertSame(0.0, Attributes::of(self::user(), self::gear())['str']['equipment']);
	}

	public function testIgnoresGearItDoesNotKnow(): void {
		$user = self::user(['items' => ['gear' => ['equipped' => ['eyewear' => 'eyewear_from_the_future']]]]);

		$this->assertSame(61.0, Attributes::of($user, self::gear())['int']['equipment']);
	}
}
