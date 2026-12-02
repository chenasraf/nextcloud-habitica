<?php

declare(strict_types=1);

namespace Controller;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Controller\ApiController;
use OCA\Habitica\Service\HabiticaService;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApiTest extends TestCase {
	private ApiController $controller;
	/** @var IAppConfig&MockObject */
	private IAppConfig $config;
	/** @var ICrypto&MockObject */
	private ICrypto $crypto;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->crypto = $this->createMock(ICrypto::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$this->controller = new ApiController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$this->config,
			$this->createMock(IL10N::class),
			$userSession,
			$this->crypto,
			$this->createMock(LoggerInterface::class),
			$this->createMock(HabiticaService::class),
		);
	}

	public function testGetSettingsDecryptsApiKey(): void {
		$this->config->method('getValueString')
			->willReturnMap([
				[Application::APP_ID, 'user_id-alice', '', false, 'habitica-user'],
				[Application::APP_ID, 'api_key-alice', '', false, 'ciphertext'],
			]);
		$this->crypto->method('decrypt')->with('ciphertext')->willReturn('secret');

		$resp = $this->controller->getSettings()->getData();

		$this->assertSame(['user_id' => 'habitica-user', 'api_key' => 'secret'], $resp);
	}

	public function testGetSettingsReturnsNullWhenUnset(): void {
		$this->config->method('getValueString')->willReturn('');

		$resp = $this->controller->getSettings()->getData();

		$this->assertSame(['user_id' => null, 'api_key' => null], $resp);
	}

	public function testPostSettingsEncryptsApiKey(): void {
		$this->crypto->method('encrypt')->with('secret')->willReturn('ciphertext');
		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(function (string $app, string $key, string $value) use (&$stored): bool {
				$stored[$key] = $value;
				return true;
			});

		$resp = $this->controller->postSettings([
			'user_id' => ' habitica-user ',
			'api_key' => 'secret',
		])->getData();

		$this->assertSame(['user_id-alice' => 'habitica-user', 'api_key-alice' => 'ciphertext'], $stored);
		$this->assertSame(['user_id' => 'habitica-user', 'api_key' => 'secret'], $resp);
	}

	public function testPostSettingsClearsEmptyValues(): void {
		$this->config->expects($this->exactly(2))->method('deleteKey');
		$this->config->expects($this->never())->method('setValueString');

		$this->controller->postSettings(['user_id' => '', 'api_key' => '']);
	}
}
