<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Controller;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Controller\AccountController;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\SyncedListService;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AccountControllerTest extends TestCase {
	/** @var CredentialStore&MockObject */
	private CredentialStore $store;
	/** @var SyncedListService&MockObject */
	private SyncedListService $syncedLists;
	/** @var HabiticaClient&MockObject */
	private HabiticaClient $habitica;
	private AccountController $controller;

	protected function setUp(): void {
		$this->store = $this->createMock(CredentialStore::class);
		$this->syncedLists = $this->createMock(SyncedListService::class);
		$this->habitica = $this->createMock(HabiticaClient::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new AccountController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			'alice',
			$this->store,
			$this->syncedLists,
			$this->habitica,
			$l10n,
		);
	}

	public function testShowNeverReturnsTheToken(): void {
		$this->store->method('get')->with('alice')->willReturn(new Credentials('habitica-id', 'secret'));
		$this->store->method('getUsername')->willReturn('hero');

		$data = $this->controller->show()->getData();

		$this->assertSame(['connected' => true, 'user_id' => 'habitica-id', 'username' => 'hero'], $data);
	}

	public function testShowWhenNotConnected(): void {
		$this->store->method('get')->willReturn(null);

		$this->assertSame(
			['connected' => false, 'user_id' => null, 'username' => null],
			$this->controller->show()->getData(),
		);
	}

	public function testUpdateValidatesThenStores(): void {
		$credentials = new Credentials('habitica-id', 'secret');
		$this->habitica->expects($this->once())->method('getUsername')->with($credentials)->willReturn('hero');
		$this->store->expects($this->once())->method('save')->with('alice', $credentials, 'hero');
		$this->store->method('get')->willReturn($credentials);
		$this->store->method('getUsername')->willReturn('hero');

		$data = $this->controller->update(' habitica-id ', ' secret ')->getData();

		$this->assertSame(['connected' => true, 'user_id' => 'habitica-id', 'username' => 'hero'], $data);
	}

	public function testUpdateRejectsMissingValues(): void {
		$this->habitica->expects($this->never())->method('getUsername');
		$this->store->expects($this->never())->method('save');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->update('habitica-id', '');
	}

	public function testUpdateRejectsCredentialsHabiticaRefuses(): void {
		$this->habitica->method('getUsername')->willThrowException(new InvalidCredentialsException('nope', 401));
		$this->store->expects($this->never())->method('save');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->update('habitica-id', 'wrong');
	}

	public function testUpdateReportsUnreachableHabitica(): void {
		$this->habitica->method('getUsername')->willThrowException(new HabiticaException('down', 0));
		$this->store->expects($this->never())->method('save');

		try {
			$this->controller->update('habitica-id', 'secret');
			$this->fail('Expected OCSException');
		} catch (OCSException $e) {
			$this->assertNotInstanceOf(OCSBadRequestException::class, $e);
			$this->assertSame(Http::STATUS_BAD_GATEWAY, $e->getCode());
		}
	}

	public function testDestroyClearsCredentialsAndSyncedLists(): void {
		$this->store->expects($this->once())->method('clear')->with('alice');
		$this->syncedLists->expects($this->once())->method('forget')->with('alice');
		$this->store->method('get')->willReturn(null);

		$this->assertFalse($this->controller->destroy()->getData()['connected']);
	}
}
