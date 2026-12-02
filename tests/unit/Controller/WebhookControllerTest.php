<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Controller;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Controller\WebhookController;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\WebhookService;
use OCA\Habitica\Sync\SyncResult;
use OCA\Habitica\Sync\SyncRunner;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebhookControllerTest extends TestCase {
	private function controller(?string $uid, SyncRunner $runner): WebhookController {
		$webhooks = $this->createMock(WebhookService::class);
		$webhooks->method('userForToken')->willReturn($uid);
		return new WebhookController(Application::APP_ID, $this->createMock(IRequest::class), $webhooks, $runner, $this->createMock(LoggerInterface::class));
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
	}

	public function testFailedSyncStillAcknowledgesTheCall(): void {
		$runner = $this->createMock(SyncRunner::class);
		$runner->method('run')->willThrowException(new HabiticaException('down', 0));

		$this->assertSame(200, $this->controller('alice', $runner)->receive('token')->getStatus());
	}
}
