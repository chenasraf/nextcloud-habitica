<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Habitica;

use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Habitica\Sleeper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class HabiticaClientTest extends TestCase {
	private const NOW = 1_800_000_000;

	/** @var IClient&MockObject */
	private IClient $http;
	/** @var list<int> */
	private array $sleeps = [];
	/** @var array<string, mixed> */
	private array $cacheData = [];
	private HabiticaClient $client;
	private Credentials $credentials;

	protected function setUp(): void {
		$this->http = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->http);

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key) => $this->cacheData[$key] ?? null);
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
			$this->cacheData[$key] = $value;
			return true;
		});
		$cache->method('remove')->willReturnCallback(function (string $key): bool {
			unset($this->cacheData[$key]);
			return true;
		});
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		$sleeper = $this->createMock(Sleeper::class);
		$sleeper->method('sleep')->willReturnCallback(function (int $seconds): void {
			$this->sleeps[] = $seconds;
		});

		$this->client = new HabiticaClient($clientService, $cacheFactory, $time, $sleeper, $this->createMock(LoggerInterface::class));
		$this->credentials = new Credentials('user-uuid', 'token');
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function response(int $status, mixed $body, array $headers = []): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn(is_string($body) ? $body : json_encode($body));
		$response->method('getHeader')->willReturnCallback(fn (string $name) => $headers[$name] ?? '');
		return $response;
	}

	public function testSendsAuthAndClientHeadersAndReturnsData(): void {
		$this->http->expects($this->once())->method('request')
			->with('GET', HabiticaClient::BASE_URL . 'tasks/user', $this->callback(function (array $options): bool {
				$this->assertSame('user-uuid', $options['headers']['x-api-user']);
				$this->assertSame('token', $options['headers']['x-api-key']);
				$this->assertSame(HabiticaClient::AUTHOR_ID . '-' . HabiticaClient::APP_NAME, $options['headers']['x-client']);
				$this->assertFalse($options['http_errors']);
				$this->assertArrayNotHasKey('body', $options);
				return true;
			}))
			->willReturn($this->response(200, ['success' => true, 'data' => [['id' => 't1']]]));

		$this->assertSame([['id' => 't1']], $this->client->request($this->credentials, 'get', 'tasks/user'));
	}

	public function testSendsJsonBody(): void {
		$this->http->expects($this->once())->method('request')
			->with('POST', $this->anything(), $this->callback(function (array $options): bool {
				$this->assertSame('application/json', $options['headers']['Content-Type']);
				$this->assertSame('{"text":"Buy milk"}', $options['body']);
				return true;
			}))
			->willReturn($this->response(201, ['success' => true, 'data' => ['id' => 't1']]));

		$this->client->request($this->credentials, 'POST', 'tasks/user', ['text' => 'Buy milk']);
	}

	public function testUnauthorizedThrowsInvalidCredentials(): void {
		$this->http->expects($this->once())->method('request')
			->willReturn($this->response(401, ['success' => false, 'message' => 'Missing authentication headers.']));

		$this->expectException(InvalidCredentialsException::class);
		$this->expectExceptionMessage('Missing authentication headers.');
		$this->client->request($this->credentials, 'GET', 'user');
	}

	public function testClientErrorThrowsWithoutRetry(): void {
		$this->http->expects($this->once())->method('request')
			->willReturn($this->response(404, ['success' => false, 'message' => 'Task not found.']));

		try {
			$this->client->request($this->credentials, 'GET', 'tasks/missing');
			$this->fail('Expected HabiticaException');
		} catch (HabiticaException $e) {
			$this->assertSame(404, $e->getCode());
			$this->assertSame('Task not found.', $e->getMessage());
		}
	}

	public function testRetriesServerErrorsWithBackoff(): void {
		$this->http->expects($this->exactly(3))->method('request')
			->willReturnOnConsecutiveCalls(
				$this->response(502, ''),
				$this->response(503, ''),
				$this->response(200, ['success' => true, 'data' => 'ok']),
			);

		$this->assertSame('ok', $this->client->request($this->credentials, 'GET', 'user'));
		$this->assertSame([1, 2], $this->sleeps);
	}

	public function testGivesUpAfterThreeServerErrors(): void {
		$this->http->expects($this->exactly(3))->method('request')->willReturn($this->response(500, ''));

		$this->expectException(HabiticaException::class);
		$this->expectExceptionCode(500);
		$this->client->request($this->credentials, 'GET', 'user');
	}

	public function testRetriesNetworkFailures(): void {
		$this->http->expects($this->exactly(2))->method('request')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new \Exception('connection refused')),
				$this->response(200, ['success' => true, 'data' => 'ok']),
			);

		$this->assertSame('ok', $this->client->request($this->credentials, 'GET', 'user'));
	}

	public function testWaitsForRetryAfterOnTooManyRequests(): void {
		$this->http->expects($this->exactly(2))->method('request')
			->willReturnOnConsecutiveCalls(
				$this->response(429, ['message' => 'Too many requests'], ['Retry-After' => '7']),
				$this->response(200, ['success' => true, 'data' => 'ok']),
			);

		$this->assertSame('ok', $this->client->request($this->credentials, 'GET', 'user'));
		$this->assertSame([7], $this->sleeps);
	}

	public function testWaitsForResetWhenRateLimitIsExhausted(): void {
		$reset = gmdate('D M d Y H:i:s \G\M\TO', self::NOW + 20);
		$this->http->expects($this->exactly(2))->method('request')
			->willReturnOnConsecutiveCalls(
				$this->response(200, ['success' => true, 'data' => 'first'], ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => $reset]),
				$this->response(200, ['success' => true, 'data' => 'second'], ['X-RateLimit-Remaining' => '29']),
			);

		$this->client->request($this->credentials, 'GET', 'user');
		$this->assertSame([], $this->sleeps);
		$this->client->request($this->credentials, 'GET', 'user');
		$this->assertSame([20], $this->sleeps);
	}

	public function testDoesNotWaitWhileRequestsRemain(): void {
		$this->http->method('request')
			->willReturn($this->response(200, ['success' => true, 'data' => 'ok'], ['X-RateLimit-Remaining' => '12']));

		$this->client->request($this->credentials, 'GET', 'user');
		$this->client->request($this->credentials, 'GET', 'user');
		$this->assertSame([], $this->sleeps);
	}

	public function testSpacedRequestsWaitBetweenCallsUntilSpacingIsTurnedOff(): void {
		$this->http->method('request')->willReturn($this->response(200, ['success' => true, 'data' => 'ok']));

		$this->client->spaceRequests(30);
		$this->client->request($this->credentials, 'GET', 'user');
		$this->client->request($this->credentials, 'GET', 'user');
		$this->client->request($this->credentials, 'GET', 'user');
		$this->assertSame([30, 30], $this->sleeps, 'the first request goes out at once');

		$this->client->spaceRequests(0);
		$this->client->request($this->credentials, 'GET', 'user');
		$this->assertSame([30, 30], $this->sleeps);
	}

	public function testClientThatDoesNotWaitGivesUpRightAway(): void {
		$reset = gmdate('D M d Y H:i:s \G\M\TO', self::NOW + 20);
		$this->http->method('request')->willReturnOnConsecutiveCalls(
			$this->response(200, ['success' => true, 'data' => 'ok'], ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => $reset]),
			$this->response(500, ''),
		);
		$this->client->request($this->credentials, 'GET', 'user');

		$impatient = $this->client->withoutWaiting();
		try {
			$impatient->request($this->credentials, 'GET', 'user');
			$this->fail('Expected the rate limit to stop the request');
		} catch (HabiticaException $e) {
			$this->assertSame(429, $e->getCode());
		}
		$this->assertSame([], $this->sleeps, 'never waits');
	}

	public function testClientThatDoesNotWaitTriesOnce(): void {
		$this->http->expects($this->once())->method('request')->willReturn($this->response(503, ''));

		$this->expectException(HabiticaException::class);
		try {
			$this->client->withoutWaiting()->request($this->credentials, 'GET', 'user');
		} finally {
			$this->assertSame([], $this->sleeps);
		}
	}

	public function testTags(): void {
		$this->http->expects($this->exactly(3))->method('request')
			->willReturnCallback(function (string $method, string $url, array $options): IResponse {
				return match ($method . ' ' . substr($url, strlen(HabiticaClient::BASE_URL))) {
					'GET tags' => $this->response(200, ['success' => true, 'data' => [
						['id' => 't1', 'name' => 'Work'],
						['name' => 'no id'],
					]]),
					'POST tags' => $this->response(201, ['success' => true, 'data' => ['id' => 't2', 'name' => json_decode($options['body'], true)['name']]]),
					'PUT tags/t1' => $this->response(200, ['success' => true, 'data' => ['id' => 't1', 'name' => 'Office']]),
				};
			});

		$this->assertSame([['id' => 't1', 'name' => 'Work']], $this->client->listTags($this->credentials));
		$this->assertSame('t2', $this->client->createTag($this->credentials, 'Home'));
		$this->client->renameTag($this->credentials, 't1', 'Office');
	}

	public function testUsernameFallsBackToProfileName(): void {
		$this->http->method('request')->willReturnOnConsecutiveCalls(
			$this->response(200, ['success' => true, 'data' => ['auth' => ['local' => ['username' => 'hero']], 'profile' => ['name' => 'Hero']]]),
			$this->response(200, ['success' => true, 'data' => ['auth' => ['local' => []], 'profile' => ['name' => 'Hero']]]),
		);

		$this->assertSame('hero', $this->client->getUsername($this->credentials));
		$this->assertSame('Hero', $this->client->getUsername($this->credentials));
	}

	public function testNoPartyIsNull(): void {
		$this->http->expects($this->once())->method('request')
			->with('GET', HabiticaClient::BASE_URL . 'groups/party')
			->willReturn($this->response(404, ['success' => false, 'message' => 'Group not found or you don\'t have access.']));

		$this->assertNull($this->client->getParty($this->credentials));
	}

	public function testQuestsLeaveTheRestOfTheContentOut(): void {
		$this->http->expects($this->once())->method('request')
			->with('GET', $this->callback(function (string $url): bool {
				$query = [];
				parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
				$this->assertSame('he', $query['language'] ?? null);
				$excluded = explode(',', (string)($query['filter'] ?? ''));
				$this->assertContains('gear', $excluded);
				$this->assertNotContains('quests', $excluded);
				return str_starts_with($url, HabiticaClient::BASE_URL . 'content?');
			}))
			->willReturn($this->response(200, ['success' => true, 'data' => ['quests' => ['vice1' => ['text' => 'Vice']]]]));

		$this->assertSame(['vice1' => ['text' => 'Vice']], $this->client->listQuests($this->credentials, 'he'));
	}

	public function testGearLeavesOutTheRestOfTheContentAndTheSlotTree(): void {
		$this->http->expects($this->once())->method('request')
			->with('GET', $this->callback(function (string $url): bool {
				$query = [];
				parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
				$excluded = explode(',', (string)($query['filter'] ?? ''));
				$this->assertContains('quests', $excluded);
				$this->assertContains('gear.tree', $excluded);
				$this->assertNotContains('gear', $excluded);
				return true;
			}))
			->willReturn($this->response(200, ['success' => true, 'data' => ['gear' => ['flat' => ['head_0' => ['int' => 1]]]]]));

		$this->assertSame(['head_0' => ['int' => 1]], $this->client->listGear($this->credentials));
	}
}
