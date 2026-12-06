<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Controller;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Controller\WebhookController;
use OCA\Habitica\Db\Delivery;
use OCA\Habitica\Db\DeliveryMapper;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\WebhookService;
use OCA\Habitica\Sync\SyncResult;
use OCA\Habitica\Sync\SyncRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebhookControllerTest extends TestCase {
	/** @var list<Delivery> */
	private array $recorded = [];

	private function controller(?string $uid, SyncRunner $runner): WebhookController {
		$webhooks = $this->createMock(WebhookService::class);
		$webhooks->method('userForToken')->willReturn($uid);
		$deliveries = $this->createMock(DeliveryMapper::class);
		$deliveries->method('record')->willReturnCallback(function (Delivery $delivery): void {
			$this->recorded[] = $delivery;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);
		return new WebhookController(Application::APP_ID, $this->createMock(IRequest::class), $webhooks, $runner, $deliveries, $time, $this->createMock(LoggerInterface::class));
	}

	public function testUnknownTokenIsRejectedAndThrottled(): void {
		$runner = $this->createMock(SyncRunner::class);
		$runner->expects($this->never())->method('run');

		$response = $this->controller(null, $runner)->receive('guess');

		$this->assertSame(404, $response->getStatus());
		$this->assertTrue($response->isThrottled());
	}

	public function testKnownTokenSyncsThatUser(): void {
		$runner = $this->createMock(SyncRunner::class);
		$runner->expects($this->once())->method('run')->with('alice')->willReturn(new SyncResult());

		$response = $this->controller('alice', $runner)->receive('token');

		$this->assertSame(200, $response->getStatus());
		$this->assertFalse($response->isThrottled());
		$this->assertCount(1, $this->recorded);
		$this->assertSame(['alice', 1_800_000_000, Delivery::SYNCED, null], [$this->recorded[0]->getUserId(), $this->recorded[0]->getReceivedAt(), $this->recorded[0]->getOutcome(), $this->recorded[0]->getError()]);
	}

	public function testACallDuringASyncIsRecordedAsBusy(): void {
		$runner = $this->createMock(SyncRunner::class);
		$runner->method('run')->willReturn(SyncResult::alreadyRunning());

		$this->controller('alice', $runner)->receive('token');

		$this->assertSame(Delivery::BUSY, $this->recorded[0]->getOutcome());
	}

	public function testAnUnknownTokenRecordsNothing(): void {
		$this->controller(null, $this->createMock(SyncRunner::class))->receive('guess');

		$this->assertSame([], $this->recorded);
	}

	public function testFailedSyncStillAcknowledgesTheCall(): void {
		$runner = $this->createMock(SyncRunner::class);
		$runner->method('run')->willThrowException(new HabiticaException('down', 0));

		$this->assertSame(200, $this->controller('alice', $runner)->receive('token')->getStatus());
		$this->assertSame([Delivery::FAILED, 'down'], [$this->recorded[0]->getOutcome(), $this->recorded[0]->getError()]);
	}
}
