<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Controller;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Controller\CharacterController;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Service\CharacterService;
use OCA\Habitica\Service\NotConnectedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CharacterControllerTest extends TestCase {
	/** @var CharacterService&MockObject */
	private CharacterService $characters;
	private CharacterController $controller;

	protected function setUp(): void {
		$this->characters = $this->createMock(CharacterService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new CharacterController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			'alice',
			$this->characters,
			$l10n,
		);
	}

	public function testReturnsTheCharacter(): void {
		$character = [
			'name' => 'Kumo', 'username' => 'kumo', 'level' => 75, 'class' => 'wizard',
			'hp' => 50.0, 'max_hp' => 50.0, 'exp' => 328.0, 'to_next_level' => 2300.0,
			'mp' => 366.0, 'max_mp' => 366.0, 'gold' => 7145.0, 'quest' => null, 'avatar' => [], 'attributes' => null,
		];
		$this->characters->method('get')->with('alice')->willReturn($character);

		$this->assertSame($character, $this->controller->show()->getData());
	}

	public function testNotConnected(): void {
		$this->characters->method('get')->willThrowException(new NotConnectedException());

		$this->expectException(OCSBadRequestException::class);
		$this->controller->show();
	}

	public function testRejectedCredentials(): void {
		$this->characters->method('get')->willThrowException(new InvalidCredentialsException('no', 401));

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Habitica no longer accepts your User ID and API Token');
		$this->controller->show();
	}

	public function testHabiticaUnreachable(): void {
		$this->characters->method('get')->willThrowException(new HabiticaException('down', 503));

		try {
			$this->controller->show();
			$this->fail('Expected OCSException');
		} catch (OCSException $e) {
			$this->assertSame(Http::STATUS_BAD_GATEWAY, $e->getCode());
		}
	}
}
