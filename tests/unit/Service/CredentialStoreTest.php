<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Service;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Service\CredentialStore;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CredentialStoreTest extends TestCase {
	/** @var array<string, string> */
	private array $userValues = [];
	/** @var array<string, string> */
	private array $appValues = [];
	/** @var ICrypto&MockObject */
	private ICrypto $crypto;
	private CredentialStore $store;

	protected function setUp(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			fn (string $uid, string $app, string $key, string $default = '') => $this->userValues["$uid/$key"] ?? $default,
		);
		$config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $value): void {
			$this->assertSame(Application::APP_ID, $app);
			$this->userValues["$uid/$key"] = $value;
		});
		$config->method('deleteUserValue')->willReturnCallback(function (string $uid, string $app, string $key): void {
			unset($this->userValues["$uid/$key"]);
		});

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturnCallback(fn (string $app, string $key) => isset($this->appValues[$key]));
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key) => $this->appValues[$key] ?? '');
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->appValues[$key]);
		});

		$this->crypto = $this->createMock(ICrypto::class);
		$this->crypto->method('encrypt')->willReturnCallback(fn (string $plain) => 'enc:' . $plain);
		$this->crypto->method('decrypt')->willReturnCallback(fn (string $cipher) => substr($cipher, 4));

		$this->store = new CredentialStore($config, $appConfig, $this->crypto, $this->createMock(LoggerInterface::class));
	}

	public function testSavesEncryptedTokenAndReadsItBack(): void {
		$this->store->save('alice', new Credentials('habitica-id', 'secret'), 'hero');

		$this->assertSame('enc:secret', $this->userValues['alice/habitica_api_token']);
		$this->assertEquals(new Credentials('habitica-id', 'secret'), $this->store->get('alice'));
		$this->assertSame('hero', $this->store->getUsername('alice'));
		$this->assertNull($this->store->get('bob'));
	}

	public function testClearRemovesEverything(): void {
		$this->store->save('alice', new Credentials('habitica-id', 'secret'), 'hero');
		$this->store->clear('alice');

		$this->assertSame([], $this->userValues);
		$this->assertNull($this->store->get('alice'));
		$this->assertNull($this->store->getUsername('alice'));
	}

	public function testUndecryptableTokenCountsAsDisconnected(): void {
		$this->userValues['alice/habitica_user_id'] = 'habitica-id';
		$this->userValues['alice/habitica_api_token'] = 'garbage';
		$this->crypto = $this->createMock(ICrypto::class);
		$store = new CredentialStore(
			$this->createConfiguredMock(IConfig::class, ['getUserValue' => 'x']),
			$this->createMock(IAppConfig::class),
			$this->crypto,
			$this->createMock(LoggerInterface::class),
		);
		$this->crypto->method('decrypt')->willThrowException(new \Exception('HMAC does not match'));

		$this->assertNull($store->get('alice'));
	}

	public function testMovesCredentialsFromAppConfig(): void {
		$this->appValues['user_id-alice'] = 'habitica-id';
		$this->appValues['api_key-alice'] = 'enc:secret';

		$this->assertEquals(new Credentials('habitica-id', 'secret'), $this->store->get('alice'));
		$this->assertSame([], $this->appValues);
		$this->assertSame('enc:secret', $this->userValues['alice/habitica_api_token']);
	}

	public function testExistingUserCredentialsWinOverAppConfig(): void {
		$this->store->save('alice', new Credentials('new-id', 'new-secret'), 'hero');
		$this->appValues['user_id-alice'] = 'old-id';
		$this->appValues['api_key-alice'] = 'enc:old-secret';

		$this->assertEquals(new Credentials('new-id', 'new-secret'), $this->store->get('alice'));
		$this->assertSame([], $this->appValues);
	}
}
