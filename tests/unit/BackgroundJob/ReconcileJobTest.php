<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\BackgroundJob;

use OCA\Habitica\BackgroundJob\ReconcileJob;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Service\WebhookService;
use OCA\Habitica\Sync\SyncResult;
use OCA\Habitica\Sync\SyncRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReconcileJobTest extends TestCase {
	private const NOW = 1_800_000_000;

	private int $now = self::NOW;
	/** @var array<string, string> user ID → last Reconcile time, as stored in user config */
	private array $reconciledAt = [];

	private function job(
		SyncedListMapper $lists,
		SyncRunner $runner,
		?CredentialStore $credentials = null,
		?WebhookService $webhooks = null,
		?HabiticaClient $habitica = null,
	): ReconcileJob {
		if ($credentials === null) {
			$credentials = $this->createMock(CredentialStore::class);
			$credentials->method('get')->willReturn(new Credentials('id', 'token'));
		}
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $this->now);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn (string $uid, string $app, string $key, string $default) => $this->reconciledAt[$uid] ?? $default);
		$config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $value): void {
			$this->reconciledAt[$uid] = $value;
		});
		return new ReconcileJob(
			$time,
			$lists,
			$runner,
			$credentials,
			$webhooks ?? $this->createMock(WebhookService::class),
			$habitica ?? $this->createMock(HabiticaClient::class),
			$config,
			$this->createMock(ActivityLog::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	/**
	 * @param list<string> $uids
	 */
	private function lists(array $uids): SyncedListMapper {
		$lists = $this->createMock(SyncedListMapper::class);
		$lists->method('findUserIds')->willReturn($uids);
		return $lists;
	}

	private function runJob(ReconcileJob $job): void {
		(fn () => $this->run(null))->call($job);
	}

	public function testEveryUserIsSyncedEvenWhenOthersFail(): void {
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

		$this->runJob($this->job($this->lists(['unreachable', 'disconnected', 'fine']), $runner));

		$this->assertSame(['unreachable', 'disconnected', 'fine'], $synced);
	}

	public function testWebhooksArePutBackAndFailuresRecorded(): void {
		$webhooks = $this->createMock(WebhookService::class);
		$webhooks->method('ensure')->willReturnCallback(fn (string $uid) => $uid === 'alice'
			? throw new HabiticaException('down', 0)
			: WebhookService::STATE_REGISTERED);
		$webhooks->expects($this->once())->method('markMissing')->with('alice');
		$runner = $this->createMock(SyncRunner::class);
		$runner->expects($this->exactly(2))->method('run');

		$this->runJob($this->job($this->lists(['alice', 'bob']), $runner, webhooks: $webhooks));
	}

	public function testUsersWithoutCredentialsAreSkipped(): void {
		$credentials = $this->createMock(CredentialStore::class);
		$credentials->method('get')->willReturn(null);
		$runner = $this->createMock(SyncRunner::class);
		$runner->expects($this->never())->method('run');

		$this->runJob($this->job($this->lists(['alice']), $runner, $credentials));
	}

	public function testOnlyUsersDueAreSyncedLongestWaitingFirst(): void {
		$runner = $this->createMock(SyncRunner::class);
		$runner->method('lastSyncAt')->willReturnCallback(fn (string $uid) => match ($uid) {
			'recent' => self::NOW - 60,
			'stale' => self::NOW - ReconcileJob::USER_INTERVAL_SECONDS,
			'staler' => self::NOW - 2 * ReconcileJob::USER_INTERVAL_SECONDS,
			default => null,
		});
		$this->reconciledAt['failing'] = (string)(self::NOW - 60);
		$synced = [];
		$runner->method('run')->willReturnCallback(function (string $uid) use (&$synced): SyncResult {
			$synced[] = $uid;
			return new SyncResult();
		});

		$this->runJob($this->job($this->lists(['recent', 'stale', 'failing', 'never', 'staler']), $runner));

		$this->assertSame(['never', 'staler', 'stale'], $synced, 'a recent sync or a recent attempt both count');
		$this->assertSame((string)self::NOW, $this->reconciledAt['stale']);
	}

	public function testStopsStartingUsersOnceItsTimeIsSpent(): void {
		$synced = [];
		$runner = $this->createMock(SyncRunner::class);
		$runner->method('run')->willReturnCallback(function (string $uid) use (&$synced): SyncResult {
			$synced[] = $uid;
			$this->now += ReconcileJob::RUN_BUDGET_SECONDS / 2;
			return new SyncResult();
		});

		$this->runJob($this->job($this->lists(['a', 'b', 'c']), $runner));

		$this->assertSame(['a', 'b'], $synced);
		$this->assertArrayNotHasKey('c', $this->reconciledAt, 'c is still due on the next run');
	}

	public function testSpacesHabiticaRequestsOnlyWhileRunning(): void {
		$habitica = $this->createMock(HabiticaClient::class);
		$spacing = [];
		$habitica->method('spaceRequests')->willReturnCallback(function (int $seconds) use (&$spacing): void {
			$spacing[] = $seconds;
		});
		$runner = $this->createMock(SyncRunner::class);
		$runner->method('run')->willThrowException(new \RuntimeException('unexpected'));

		$this->runJob($this->job($this->lists(['alice']), $runner, habitica: $habitica));

		$this->assertSame([ReconcileJob::REQUEST_SPACING_SECONDS, 0], $spacing);
	}

	public function testWakesEveryFiveMinutes(): void {
		$job = $this->job($this->lists([]), $this->createMock(SyncRunner::class));

		// TimedJob::getInterval() is missing on older servers.
		$this->assertSame(300, (fn () => $this->interval)->call($job));
	}
}
