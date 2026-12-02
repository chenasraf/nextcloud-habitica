<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Service;

use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CreatedTags;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Service\SyncedListService;
use OCA\Habitica\Tasks\TaskListStore;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncedListServiceTest extends TestCase {
	/** @var array<int, SyncedList> rows by ID */
	private array $rows = [];
	private int $nextId = 1;
	/** @var list<array{id: int, name: string, color: string|null, shared: bool}> */
	private array $taskLists = [];
	/** @var list<array{id: string, name: string}> */
	private array $tags = [];
	/** @var list<string> */
	private array $createdTags = [];
	/** @var list<array{string, string}> */
	private array $renamedTags = [];
	/** @var CredentialStore&MockObject */
	private CredentialStore $credentials;
	/** @var HabiticaClient&MockObject */
	private HabiticaClient $habitica;
	/** @var TaskListStore&MockObject */
	private TaskListStore $store;
	private SyncedListService $service;

	protected function setUp(): void {
		$mapper = $this->createMock(SyncedListMapper::class);
		$mapper->method('findForUser')->willReturnCallback(
			fn (string $uid) => array_values(array_filter($this->rows, fn (SyncedList $r) => $r->getUserId() === $uid)),
		);
		$mapper->method('insert')->willReturnCallback(function (SyncedList $row): SyncedList {
			$row->setId($this->nextId++);
			$this->rows[$row->getId()] = $row;
			return $row;
		});
		$mapper->method('update')->willReturnArgument(0);
		$mapper->method('delete')->willReturnCallback(function (SyncedList $row): SyncedList {
			unset($this->rows[$row->getId()]);
			return $row;
		});
		$mapper->method('deleteForUser')->willReturnCallback(function (string $uid): void {
			$this->rows = array_filter($this->rows, fn (SyncedList $r) => $r->getUserId() !== $uid);
		});

		$this->store = $this->createMock(TaskListStore::class);
		$this->store->method('writableTaskLists')->willReturnCallback(fn () => $this->taskLists);

		$this->credentials = $this->createMock(CredentialStore::class);
		$this->credentials->method('get')->willReturn(new Credentials('habitica-id', 'secret'));

		$this->habitica = $this->createMock(HabiticaClient::class);
		$this->habitica->method('listTags')->willReturnCallback(fn () => $this->tags);
		$this->habitica->method('createTag')->willReturnCallback(function (Credentials $c, string $name): string {
			$this->createdTags[] = $name;
			$id = 'tag-' . count($this->createdTags);
			$this->tags[] = ['id' => $id, 'name' => $name];
			return $id;
		});
		$this->habitica->method('renameTag')->willReturnCallback(function (Credentials $c, string $id, string $name): void {
			$this->renamedTags[] = [$id, $name];
		});

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);

		$this->service = new SyncedListService($mapper, $this->createMock(LinkMapper::class), $this->createMock(CreatedTags::class), $this->createMock(ActivityLog::class), $this->store, $this->credentials, $this->habitica, $time, $this->createMock(LoggerInterface::class));

		$this->taskLists = [
			['id' => 10, 'name' => 'Personal', 'color' => '#0082c9', 'shared' => false],
			['id' => 20, 'name' => 'Work', 'color' => null, 'shared' => false],
			['id' => 30, 'name' => 'Family', 'color' => null, 'shared' => true],
		];
	}

	/**
	 * @param list<array{id: int, synced: bool, default: bool}> $overview
	 * @return array<int, string>
	 */
	private static function states(array $overview): array {
		$states = [];
		foreach ($overview as $list) {
			$states[$list['id']] = $list['synced'] ? ($list['default'] ? 'default' : 'synced') : '-';
		}
		return $states;
	}

	public function testNothingIsSyncedAtFirst(): void {
		$this->assertSame([10 => '-', 20 => '-', 30 => '-'], self::states($this->service->overview('alice')));
	}

	public function testSyncingListsCreatesListTagsAndPicksADefault(): void {
		$overview = $this->service->update('alice', [10, 20], null);

		$this->assertSame([10 => 'default', 20 => 'synced', 30 => '-'], self::states($overview));
		$this->assertSame(['Personal', 'Work'], $this->createdTags);
		$this->assertSame(['tag-1', 'tag-2'], array_map(fn (SyncedList $r) => $r->getListTagId(), array_values($this->rows)));
	}

	public function testExistingHabiticaTagWithTheSameNameIsReused(): void {
		$this->tags = [['id' => 'existing', 'name' => 'Work']];

		$this->service->update('alice', [20], null);

		$this->assertSame([], $this->createdTags);
		$this->assertSame('existing', array_values($this->rows)[0]->getListTagId());
	}

	public function testChosenDefaultWins(): void {
		$overview = $this->service->update('alice', [10, 20], 20);

		$this->assertSame([10 => 'synced', 20 => 'default', 30 => '-'], self::states($overview));
	}

	public function testDefaultStaysWhenAnotherListIsAdded(): void {
		$this->service->update('alice', [20], null);
		$overview = $this->service->update('alice', [10, 20], null);

		$this->assertSame([10 => 'synced', 20 => 'default', 30 => '-'], self::states($overview));
	}

	public function testRemovingTheDefaultMovesItToARemainingList(): void {
		$this->service->update('alice', [10, 20], 10);
		$overview = $this->service->update('alice', [20], null);

		$this->assertSame([10 => '-', 20 => 'default', 30 => '-'], self::states($overview));
	}

	public function testUnsyncingKeepsTheListTag(): void {
		$this->service->update('alice', [10], null);
		$this->service->update('alice', [], null);
		$this->service->update('alice', [10], null);

		$this->assertSame(['Personal'], $this->createdTags, 'the tag from the first time is found again by name');
	}

	public function testUnknownListIsRejected(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->service->update('alice', [10, 99], null);
	}

	public function testRequiresAConnectedAccount(): void {
		$credentials = $this->createMock(CredentialStore::class);
		$credentials->method('get')->willReturn(null);
		$service = new SyncedListService(
			$this->createMock(SyncedListMapper::class),
			$this->createMock(LinkMapper::class),
			$this->createMock(CreatedTags::class),
			$this->createMock(ActivityLog::class),
			$this->store,
			$credentials,
			$this->habitica,
			$this->createMock(ITimeFactory::class),
			$this->createMock(LoggerInterface::class),
		);

		$this->expectException(NotConnectedException::class);
		$service->update('alice', [10], null);
	}

	public function testRenamedListRenamesItsTag(): void {
		$this->service->update('alice', [10], null);
		$this->taskLists[0]['name'] = 'Home';

		$this->service->overview('alice');
		$this->service->overview('alice');

		$this->assertSame([['tag-1', 'Home']], $this->renamedTags, 'renamed once, then remembered');
	}

	public function testFailedTagRenameIsRetriedLater(): void {
		$this->service->update('alice', [10], null);
		$this->taskLists[0]['name'] = 'Home';
		$failing = $this->createMock(HabiticaClient::class);
		$failing->method('renameTag')->willThrowException(new HabiticaException('down', 0));
		$service = new SyncedListService(
			$this->createConfiguredMock(SyncedListMapper::class, ['findForUser' => array_values($this->rows)]),
			$this->createMock(LinkMapper::class),
			$this->createMock(CreatedTags::class),
			$this->createMock(ActivityLog::class),
			$this->store,
			$this->credentials,
			$failing,
			$this->createMock(ITimeFactory::class),
			$this->createMock(LoggerInterface::class),
		);

		$service->overview('alice');

		$this->assertSame('Personal', array_values($this->rows)[0]->getListTagName());
	}

	public function testCreatingAHabiticaListSyncsIt(): void {
		$this->service->update('alice', [10], null);
		$this->store->expects($this->once())->method('createTaskList')->with('alice', 'Habitica')
			->willReturnCallback(function (): int {
				$this->taskLists[] = ['id' => 40, 'name' => 'Habitica', 'color' => null, 'shared' => false];
				return 40;
			});

		$overview = $this->service->createHabiticaList('alice', 'Habitica');

		$this->assertSame([10 => 'default', 20 => '-', 30 => '-', 40 => 'synced'], self::states($overview));
	}

	public function testNoListIsCreatedWhenHabiticaRejectsTheCredentials(): void {
		$habitica = $this->createMock(HabiticaClient::class);
		$habitica->method('listTags')->willThrowException(new InvalidCredentialsException('nope', 401));
		$this->store->expects($this->never())->method('createTaskList');
		$service = new SyncedListService(
			$this->createMock(SyncedListMapper::class),
			$this->createMock(LinkMapper::class),
			$this->createMock(CreatedTags::class),
			$this->createMock(ActivityLog::class),
			$this->store,
			$this->credentials,
			$habitica,
			$this->createMock(ITimeFactory::class),
			$this->createMock(LoggerInterface::class),
		);

		$this->expectException(InvalidCredentialsException::class);
		$service->createHabiticaList('alice', 'Habitica');
	}

	public function testFirstHabiticaListBecomesTheDefault(): void {
		$this->store->method('createTaskList')->willReturnCallback(function (): int {
			$this->taskLists[] = ['id' => 40, 'name' => 'Habitica', 'color' => null, 'shared' => false];
			return 40;
		});

		$overview = $this->service->createHabiticaList('alice', 'Habitica');

		$this->assertSame('default', self::states($overview)[40]);
	}

	public function testForgetRemovesOnlyThatUsersLists(): void {
		$this->service->update('alice', [10], null);
		$this->service->update('bob', [20], null);

		$this->service->forget('alice');

		$this->assertSame(['bob'], array_values(array_map(fn (SyncedList $r) => $r->getUserId(), $this->rows)));
	}
}
