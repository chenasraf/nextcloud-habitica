<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\BackgroundJob;

use OCA\Habitica\BackgroundJob\ReconcileJob;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Service\WebhookService;
use OCA\Habitica\Sync\SyncResult;
use OCA\Habitica\Sync\SyncRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReconcileJobTest extends TestCase {
	private function job(SyncedListMapper $lists, SyncRunner $runner, ?CredentialStore $credentials = null, ?WebhookService $webhooks = null): ReconcileJob {
		if ($credentials === null) {
			$credentials = $this->createMock(CredentialStore::class);
			$credentials->method('get')->willReturn(new Credentials('id', 'token'));
		}
		return new ReconcileJob(
			$this->createMock(ITimeFactory::class),
			$lists,
			$runner,
			$credentials,
			$webhooks ?? $this->createMock(WebhookService::class),
			$this->createMock(ActivityLog::class),
			$this->createMock(LoggerInterface::class),
		);
	}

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

		(fn () => $this->run(null))->call($this->job($lists, $runner));

		$this->assertSame(['unreachable', 'disconnected', 'fine'], $synced);
	}

	public function testWebhooksArePutBackAndFailuresRecorded(): void {
		$lists = $this->createMock(SyncedListMapper::class);
		$lists->method('findUserIds')->willReturn(['alice', 'bob']);
		$webhooks = $this->createMock(WebhookService::class);
		$webhooks->method('ensure')->willReturnCallback(fn (string $uid) => $uid === 'alice'
			? throw new HabiticaException('down', 0)
			: WebhookService::STATE_REGISTERED);
		$webhooks->expects($this->once())->method('markMissing')->with('alice');
		$runner = $this->createMock(SyncRunner::class);
		$runner->expects($this->exactly(2))->method('run');

		(fn () => $this->run(null))->call($this->job($lists, $runner, webhooks: $webhooks));
	}

	public function testUsersWithoutCredentialsAreSkipped(): void {
		$lists = $this->createMock(SyncedListMapper::class);
		$lists->method('findUserIds')->willReturn(['alice']);
		$credentials = $this->createMock(CredentialStore::class);
		$credentials->method('get')->willReturn(null);
		$runner = $this->createMock(SyncRunner::class);
		$runner->expects($this->never())->method('run');

		(fn () => $this->run(null))->call($this->job($lists, $runner, $credentials));
	}

	public function testRunsAboutEveryTwentyMinutes(): void {
		$job = $this->job($this->createMock(SyncedListMapper::class), $this->createMock(SyncRunner::class));

		$this->assertSame(1200, $job->getInterval());
	}
}
