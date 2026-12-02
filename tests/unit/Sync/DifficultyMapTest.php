<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Sync;

use OCA\Habitica\Sync\DifficultyMap;
use PHPUnit\Framework\TestCase;

class DifficultyMapTest extends TestCase {
	public function testDefaults(): void {
		$map = new DifficultyMap();

		$this->assertSame('trivial', $map->difficultyForPriority(0));
		$this->assertSame('hard', $map->difficultyForPriority(1));
		$this->assertSame('hard', $map->difficultyForPriority(4));
		$this->assertSame('medium', $map->difficultyForPriority(5));
		$this->assertSame('easy', $map->difficultyForPriority(6));
		$this->assertSame('easy', $map->difficultyForPriority(9));
		$this->assertSame(1, $map->priorityForDifficulty('hard'));
		$this->assertSame(5, $map->priorityForDifficulty('medium'));
		$this->assertSame(9, $map->priorityForDifficulty('easy'));
		$this->assertSame(0, $map->priorityForDifficulty('trivial'));
	}

	public function testOverridesReplaceOnlyWhatTheyName(): void {
		$map = new DifficultyMap(['0' => 'easy', '7' => 'medium'], ['trivial' => 8]);

		$this->assertSame('easy', $map->difficultyForPriority(0));
		$this->assertSame('medium', $map->difficultyForPriority(7));
		$this->assertSame('easy', $map->difficultyForPriority(6));
		$this->assertSame(8, $map->priorityForDifficulty('trivial'));
		$this->assertSame(1, $map->priorityForDifficulty('hard'));
	}

	public function testInvalidOverridesAreIgnored(): void {
		$map = new DifficultyMap(['3' => 'legendary', '12' => 'hard'], ['hard' => 11, 'easy' => '4']);

		$this->assertSame('hard', $map->difficultyForPriority(3));
		$this->assertSame(1, $map->priorityForDifficulty('hard'));
		$this->assertSame(9, $map->priorityForDifficulty('easy'));
	}

	public function testListOfDifficultiesIndexedByPriority(): void {
		$map = new DifficultyMap(['trivial', 'hard', 'hard', 'hard', 'hard', 'medium', 'easy', 'easy', 'easy', 'medium']);

		$this->assertSame('medium', $map->difficultyForPriority(9));
	}

	public function testHabiticaNumbers(): void {
		$this->assertSame(0.1, DifficultyMap::habiticaPriority('trivial'));
		$this->assertSame(2.0, DifficultyMap::habiticaPriority('hard'));
		$this->assertSame('medium', DifficultyMap::fromHabiticaPriority(1.5));
		$this->assertSame('trivial', DifficultyMap::fromHabiticaPriority(0.1));
		$this->assertSame('easy', DifficultyMap::fromHabiticaPriority(null));
	}
}
