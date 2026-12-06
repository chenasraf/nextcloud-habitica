<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Service;

use OCA\Habitica\Db\DeliveryMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Service\WebhookService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WebhookServiceTest extends TestCase {
	private const BASE = 'https://cloud.example/index.php/apps/habitica/webhook/';

	/** @var array<string, string> */
	private array $values = [];
	/** @var list<array<string, mixed>> */
	private array $remote = [];
	/** @var list<string> */
	private array $calls = [];
	private int $tokens = 0;
	/** @var HabiticaClient&MockObject */
	private HabiticaClient $habitica;
	private WebhookService $service;
	private Credentials $credentials;

	protected function setUp(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn (string $uid, string $app, string $key) => $this->values["$uid/$key"] ?? '');
		$config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $value): void {
			$this->values["$uid/$key"] = $value;
		});
		$config->method('deleteUserValue')->willReturnCallback(function (string $uid, string $app, string $key): void {
			unset($this->values["$uid/$key"]);
		});
		$config->method('getUsersForUserValue')->willReturnCallback(function (string $app, string $key, string $value): array {
			$uids = [];
			foreach ($this->values as $k => $v) {
				[$uid, $name] = explode('/', $k, 2);
				if ($name === $key && $v === $value) {
					$uids[] = $uid;
				}
			}
			return $uids;
		});

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(fn (string $route, array $params) => self::BASE . $params['token']);

		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturnCallback(fn () => 'token' . ++$this->tokens);

		$this->habitica = $this->createMock(HabiticaClient::class);
		$this->habitica->method('listWebhooks')->willReturnCallback(fn () => $this->remote);
		$this->habitica->method('createWebhook')->willReturnCallback(function (Credentials $c, array $webhook): void {
			$this->calls[] = 'create';
			$this->remote[] = ['id' => 'wh-' . count($this->remote), 'enabled' => true, 'failures' => 0] + $webhook;
		});
		$this->habitica->method('updateWebhook')->willReturnCallback(function (Credentials $c, string $id, array $changes): void {
			$this->calls[] = 'update:' . implode(',', array_keys($changes));
			foreach ($this->remote as $i => $webhook) {
				if ($webhook['id'] === $id) {
					$this->remote[$i] = $changes + $webhook;
				}
			}
		});
		$this->habitica->method('deleteWebhook')->willReturnCallback(function (Credentials $c, string $id): void {
			$this->calls[] = 'delete:' . $id;
			$this->remote = array_values(array_filter($this->remote, fn ($w) => $w['id'] !== $id));
		});

		$this->service = new WebhookService($this->habitica, $config, $urls, $random, $this->createMock(ITimeFactory::class), $this->createMock(DeliveryMapper::class));
		$this->credentials = new Credentials('habitica-id', 'secret');
	}

	public function testRegistersOnceAndRecognisesTheTokenItHandedOut(): void {
		$this->assertSame('registered', $this->service->ensure('alice', $this->credentials));
		$this->assertSame('registered', $this->service->ensure('alice', $this->credentials));

		$this->assertSame(['create'], $this->calls);
		$this->assertSame(self::BASE . 'token1', $this->remote[0]['url']);
		$this->assertSame('taskActivity', $this->remote[0]['type']);
		$this->assertSame('alice', $this->service->userForToken('token1'));
		$this->assertNull($this->service->userForToken('token2'));
		$this->assertNull($this->service->userForToken(''));
		$this->assertStringNotContainsString('token1', implode(' ', $this->values), 'only a hash of the token is stored');
	}

	public function testOtherWebhooksAreNeverTouched(): void {
		$this->remote = [
			['id' => 'theirs', 'url' => 'https://example.com/hook', 'enabled' => false],
			['id' => 'other-server', 'url' => 'https://other.example/index.php/apps/habitica/webhook/x', 'enabled' => false],
		];

		$this->service->ensure('alice', $this->credentials);
		$this->service->remove('alice', $this->credentials);

		$this->assertSame(['create', 'delete:wh-2'], $this->calls);
		$this->assertCount(2, $this->remote);
	}

	public function testSwitchedOffWebhookIsSwitchedBackOn(): void {
		$this->service->ensure('alice', $this->credentials);
		$this->remote[0]['enabled'] = false;

		$this->assertSame('registered', $this->service->ensure('alice', $this->credentials));
		$this->assertSame(['create', 'update:enabled'], $this->calls);
	}

	public function testUnknownTokenIsReplaced(): void {
		$this->service->ensure('bob', $this->credentials);
		$this->remote[0]['url'] = self::BASE . 'lost-token';
		$this->calls = [];

		$this->service->ensure('alice', $this->credentials);

		$this->assertSame(['update:url'], $this->calls);
		$this->assertSame(self::BASE . 'token2', $this->remote[0]['url']);
		$this->assertSame('alice', $this->service->userForToken('token2'));
	}

	public function testAWebhookMissingAnActivityIsUpdated(): void {
		$this->service->ensure('alice', $this->credentials);
		unset($this->remote[0]['options']['checklistScored']);

		$this->service->ensure('alice', $this->credentials);

		$this->assertSame(['create', 'update:options'], $this->calls);
		$this->assertTrue($this->remote[0]['options']['checklistScored']);
	}

	public function testFailingDeliveriesAreReported(): void {
		$this->service->ensure('alice', $this->credentials);
		$this->remote[0]['failures'] = 3;

		$this->assertSame('failing', $this->service->ensure('alice', $this->credentials));
		$this->assertSame('failing', $this->service->state('alice'));
	}

	public function testRemoveForgetsTheToken(): void {
		$this->service->ensure('alice', $this->credentials);
		$this->service->remove('alice', $this->credentials);

		$this->assertSame([], $this->remote);
		$this->assertNull($this->service->userForToken('token1'));
		$this->assertNull($this->service->state('alice'));
	}
}
