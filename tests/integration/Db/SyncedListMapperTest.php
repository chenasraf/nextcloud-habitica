<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Integration\Db;

use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('DB')]
class SyncedListMapperTest extends TestCase {
	private const ALICE = 'habitica-test-alice';
	private const BOB = 'habitica-test-bob';

	private SyncedListMapper $mapper;

	protected function setUp(): void {
		$this->mapper = new SyncedListMapper(Server::get(IDBConnection::class));
		$this->mapper->deleteForUser(self::ALICE);
		$this->mapper->deleteForUser(self::BOB);
	}

	protected function tearDown(): void {
		$this->mapper->deleteForUser(self::ALICE);
		$this->mapper->deleteForUser(self::BOB);
	}

	private function row(string $uid, int $calendarId, bool $default = false): SyncedList {
		$row = new SyncedList();
		$row->setUserId($uid);
		$row->setCalendarId($calendarId);
		$row->setListTagId('tag-' . $calendarId);
		$row->setListTagName('List ' . $calendarId);
		$row->setIsDefault($default);
		$row->setCreatedAt(1_800_000_000);
		return $this->mapper->insert($row);
	}

	public function testRoundTripsEveryField(): void {
		$this->row(self::ALICE, 7, true);

		$rows = $this->mapper->findForUser(self::ALICE);

		$this->assertCount(1, $rows);
		$this->assertSame(7, $rows[0]->getCalendarId());
		$this->assertSame('tag-7', $rows[0]->getListTagId());
		$this->assertSame('List 7', $rows[0]->getListTagName());
		$this->assertTrue($rows[0]->isDefault());
		$this->assertNull($rows[0]->getFirstSyncedAt());
		$this->assertSame(1_800_000_000, $rows[0]->getCreatedAt());
	}

	public function testNonDefaultReadsBackAsFalse(): void {
		$this->row(self::ALICE, 7);

		$this->assertFalse($this->mapper->findForUser(self::ALICE)[0]->isDefault());
	}

	public function testRowsAreScopedPerUser(): void {
		$this->row(self::ALICE, 7);
		$this->row(self::ALICE, 8);
		$this->row(self::BOB, 7);

		$this->mapper->deleteForUser(self::ALICE);

		$this->assertSame([], $this->mapper->findForUser(self::ALICE));
		$this->assertCount(1, $this->mapper->findForUser(self::BOB));
	}

	public function testOneRowPerUserAndList(): void {
		$this->row(self::ALICE, 7);

		$this->expectException(\OCP\DB\Exception::class);
		$this->row(self::ALICE, 7);
	}
}
