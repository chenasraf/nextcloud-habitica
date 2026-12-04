<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Service;

use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Service\CharacterService;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CharacterServiceTest extends TestCase {
	/** @var HabiticaClient&MockObject */
	private HabiticaClient $habitica;
	/** @var CredentialStore&MockObject */
	private CredentialStore $store;
	/** @var array<string, mixed> */
	private array $cacheData = [];
	private CharacterService $service;

	protected function setUp(): void {
		$this->habitica = $this->createMock(HabiticaClient::class);
		$this->habitica->method('withoutWaiting')->willReturn($this->habitica);
		$this->store = $this->createMock(CredentialStore::class);
		$this->store->method('get')->willReturnCallback(
			fn (string $uid) => $uid === 'alice' ? new Credentials('habitica-id', 'token') : null,
		);

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key) => $this->cacheData[$key] ?? null);
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
			$this->cacheData[$key] = $value;
			return true;
		});
		$cache->method('remove')->willReturnCallback(function (string $key): bool {
			unset($this->cacheData[$key]);
			return true;
		});
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$this->service = new CharacterService($this->store, $this->habitica, $cacheFactory);
	}

	/**
	 * @param array<string, mixed> $stats
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private static function user(array $stats = [], array $extra = []): array {
		return array_replace_recursive([
			'auth' => ['local' => ['username' => 'kumo']],
			'profile' => ['name' => 'Kumo'],
			'flags' => ['classSelected' => true],
			'preferences' => ['disableClasses' => false, 'language' => 'en'],
			'party' => ['_id' => null],
			'stats' => [
				'hp' => 42.6, 'maxHealth' => 50, 'exp' => 328, 'toNextLevel' => 2300,
				'mp' => 120.5, 'maxMP' => 366, 'gp' => 7145.8, 'lvl' => 75, 'class' => 'wizard',
			],
		], ['stats' => $stats], $extra);
	}

	public function testDescribesTheCharacter(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user());
		$this->habitica->expects($this->never())->method('getParty');

		$this->assertSame([
			'name' => 'Kumo',
			'username' => 'kumo',
			'level' => 75,
			'class' => 'wizard',
			'hp' => 42.6,
			'max_hp' => 50.0,
			'exp' => 328.0,
			'to_next_level' => 2300.0,
			'mp' => 120.5,
			'max_mp' => 366.0,
			'gold' => 7145.8,
			'quest' => null,
			'avatar' => [['sprite' => 'head_0.png', 'x' => 24, 'y' => 24, 'anchor' => 'top']],
			'attributes' => [
				'str' => ['total' => 37.0, 'level' => 37, 'equipment' => 0.0, 'allocated' => 0.0, 'buffs' => 0.0],
				'int' => ['total' => 37.0, 'level' => 37, 'equipment' => 0.0, 'allocated' => 0.0, 'buffs' => 0.0],
				'con' => ['total' => 37.0, 'level' => 37, 'equipment' => 0.0, 'allocated' => 0.0, 'buffs' => 0.0],
				'per' => ['total' => 37.0, 'level' => 37, 'equipment' => 0.0, 'allocated' => 0.0, 'buffs' => 0.0],
			],
		], $this->service->get('alice'));
	}

	public function testAddsUpEquippedGearFromHabiticasCatalogue(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user(['int' => 32], [
			'items' => ['gear' => ['equipped' => ['weapon' => 'weapon_wizard_6']]],
		]));
		$this->habitica->expects($this->once())->method('listGear')->willReturn([
			'weapon_wizard_6' => ['klass' => 'wizard', 'int' => 18, 'per' => 10],
		]);

		$this->assertSame(105.0, $this->service->get('alice')['attributes']['int']['total'] ?? null);
		$this->service->forget('alice');
		$this->assertSame(105.0, $this->service->get('alice')['attributes']['int']['total'] ?? null);
	}

	public function testLeavesTheAttributesOutWhenTheGearCannotBeLoadedAndTriesAgainNextTime(): void {
		$this->habitica->expects($this->exactly(2))->method('getFullUser')->willReturn(self::user());
		$this->habitica->method('listGear')->willThrowException(new HabiticaException('down', 503));

		$character = $this->service->get('alice');
		$this->service->get('alice');

		$this->assertNull($character['attributes']);
		$this->assertSame(328.0, $character['exp']);
	}

	public function testHasNoClassOrManaBeforeChoosingOne(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user(extra: ['flags' => ['classSelected' => false]]));

		$character = $this->service->get('alice');

		$this->assertNull($character['class']);
		$this->assertNull($character['mp']);
		$this->assertNull($character['max_mp']);
	}

	public function testHasNoClassOrManaWithClassesTurnedOff(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user(extra: ['preferences' => ['disableClasses' => true]]));

		$this->assertNull($this->service->get('alice')['mp']);
	}

	public function testKeepsTheCharacterUntilForgotten(): void {
		$this->habitica->expects($this->exactly(2))->method('getFullUser')
			->willReturnOnConsecutiveCalls(self::user(), self::user(['exp' => 400]));

		$this->assertSame(328.0, $this->service->get('alice')['exp']);
		$this->assertSame(328.0, $this->service->get('alice')['exp']);

		$this->service->forget('alice');

		$this->assertSame(400.0, $this->service->get('alice')['exp']);
	}

	public function testShowsABossQuestInTheUsersLanguage(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user(extra: [
			'party' => ['_id' => 'party-id'],
			'preferences' => ['language' => 'de'],
		]));
		$this->habitica->method('getParty')->willReturn([
			'quest' => ['key' => 'vice1', 'active' => true, 'progress' => ['hp' => 512.3, 'collect' => []]],
		]);
		$this->habitica->expects($this->once())->method('listQuests')->with($this->anything(), 'de')->willReturn([
			'vice1' => ['text' => 'Vice, Part 1', 'boss' => ['name' => "Vice's Shade", 'hp' => 750]],
			'other' => ['text' => 'Other'],
		]);

		$this->assertSame(
			['name' => 'Vice, Part 1', 'boss' => ['name' => "Vice's Shade", 'hp' => 512.3, 'max_hp' => 750.0], 'collect' => []],
			$this->service->get('alice')['quest'],
		);
	}

	public function testShowsACollectionQuest(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user(extra: ['party' => ['_id' => 'party-id']]));
		$this->habitica->method('getParty')->willReturn([
			'quest' => ['key' => 'coral', 'active' => true, 'progress' => ['collect' => ['fireCoral' => 7]]],
		]);
		$this->habitica->method('listQuests')->willReturn([
			'coral' => ['text' => 'Message in a Bottle', 'collect' => [
				'fireCoral' => ['text' => 'Fire Coral', 'count' => 20],
				'blueFins' => ['text' => 'Blue Fins', 'count' => 20],
			]],
		]);

		$this->assertSame([
			'name' => 'Message in a Bottle',
			'boss' => null,
			'collect' => [
				['name' => 'Fire Coral', 'have' => 7, 'need' => 20],
				['name' => 'Blue Fins', 'have' => 0, 'need' => 20],
			],
		], $this->service->get('alice')['quest']);
	}

	public function testNoQuestWhileThePartyIsNotOnOne(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user(extra: ['party' => ['_id' => 'party-id']]));
		$this->habitica->method('getParty')->willReturn(['quest' => ['key' => 'vice1', 'active' => false]]);
		$this->habitica->expects($this->never())->method('listQuests');

		$this->assertNull($this->service->get('alice')['quest']);
	}

	public function testFetchesTheQuestCatalogueOncePerLanguage(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user(extra: ['party' => ['_id' => 'party-id']]));
		$this->habitica->method('getParty')->willReturn(['quest' => ['key' => 'vice1', 'active' => true, 'progress' => []]]);
		$this->habitica->expects($this->once())->method('listQuests')->willReturn([
			'vice1' => ['text' => 'Vice, Part 1', 'boss' => ['name' => 'Shade', 'hp' => 750]],
		]);

		$this->service->get('alice');
		$this->service->forget('alice');
		$quest = $this->service->get('alice')['quest'];

		$this->assertSame(750.0, $quest['boss']['hp'] ?? null);
	}

	public function testShowsTheStatsWhenTheQuestCannotBeLoadedAndTriesAgainNextTime(): void {
		$this->habitica->expects($this->exactly(2))->method('getFullUser')
			->willReturn(self::user(extra: ['party' => ['_id' => 'party-id']]));
		$this->habitica->method('getParty')->willThrowException(new HabiticaException('down', 503));

		$this->assertNull($this->service->get('alice')['quest']);
		$this->service->get('alice');
	}

	public function testRejectedCredentialsAreNotHidden(): void {
		$this->habitica->method('getFullUser')->willReturn(self::user(extra: ['party' => ['_id' => 'party-id']]));
		$this->habitica->method('getParty')->willThrowException(new InvalidCredentialsException('no', 401));

		$this->expectException(InvalidCredentialsException::class);
		$this->service->get('alice');
	}

	public function testRequiresAConnectedAccount(): void {
		$this->expectException(NotConnectedException::class);
		$this->service->get('bob');
	}
}
