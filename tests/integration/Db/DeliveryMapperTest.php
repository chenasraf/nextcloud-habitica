<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Integration\Db;

use OCA\Habitica\Db\Delivery;
use OCA\Habitica\Db\DeliveryMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('DB')]
class DeliveryMapperTest extends TestCase {
	private const ALICE = 'habitica-test-alice';
	private const BOB = 'habitica-test-bob';

	private DeliveryMapper $mapper;

	protected function setUp(): void {
		$this->mapper = new DeliveryMapper(Server::get(IDBConnection::class));
		$this->mapper->deleteForUser(self::ALICE);
		$this->mapper->deleteForUser(self::BOB);
	}

	protected function tearDown(): void {
		$this->mapper->deleteForUser(self::ALICE);
		$this->mapper->deleteForUser(self::BOB);
	}

	private function record(string $uid, int $at): void {
		$delivery = new Delivery();
		$delivery->setUserId($uid);
		$delivery->setReceivedAt($at);
		$delivery->setOutcome(Delivery::SYNCED);
		$delivery->setDurationMs(10);
		$this->mapper->record($delivery);
	}

	public function testKeepsEachUsersMostRecentDeliveries(): void {
		$this->record(self::BOB, 1);
		for ($at = 1; $at <= DeliveryMapper::KEEP + 5; $at++) {
			$this->record(self::ALICE, $at);
		}

		$kept = $this->mapper->findForUser(self::ALICE, 100);

		$this->assertCount(DeliveryMapper::KEEP, $kept);
		$this->assertSame(DeliveryMapper::KEEP + 5, $kept[0]->getReceivedAt(), 'newest first');
		$this->assertSame(6, $kept[DeliveryMapper::KEEP - 1]->getReceivedAt());
		$this->assertCount(1, $this->mapper->findForUser(self::BOB), 'other users keep theirs');
	}
}
