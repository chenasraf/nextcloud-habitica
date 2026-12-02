<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\BackgroundJob;

use OCA\Habitica\BackgroundJob\ReconcileJob;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Sync\SyncResult;
use OCA\Habitica\Sync\SyncRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReconcileJobTest extends TestCase {
	public function testEveryUserIsSyncedEvenWhenOthersFail(): void {
		$lists = $this->createMock(SyncedListMapper::class);
		$lists->method('findUserIds')->willReturn(['unreachable', 'disconnected', 'fine']);

		$synced = [];
		$runner = $this->createMock(SyncRunner::class);
		$runner->method('run')->willReturnCallback(function (string $uid) use (&$synced): SyncResult {
			$synced[] = $uid;
			return match ($uid) {
				'unreachable' => throw new HabiticaException('down', 0),
				'disconnected' => throw new NotConnectedException(),
				default => new SyncResult(),
			};
		});

		$job = new ReconcileJob($this->createMock(ITimeFactory::class), $lists, $runner, $this->createMock(LoggerInterface::class));
		(fn () => $this->run(null))->call($job);

		$this->assertSame(['unreachable', 'disconnected', 'fine'], $synced);
	}

	public function testRunsAboutEveryTwentyMinutes(): void {
		$job = new ReconcileJob(
			$this->createMock(ITimeFactory::class),
			$this->createMock(SyncedListMapper::class),
			$this->createMock(SyncRunner::class),
			$this->createMock(LoggerInterface::class),
		);

		$this->assertSame(1200, $job->getInterval());
	}
}
