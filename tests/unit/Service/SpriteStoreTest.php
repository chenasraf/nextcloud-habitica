<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Service;

use OCA\Habitica\Service\SpriteStore;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SpriteStoreTest extends TestCase {
	private const PNG = "\x89PNG\r\n\x1a\nimage-bytes";

	/** @var IClient&MockObject */
	private IClient $http;
	/** @var array<string, string> Stored sprites by name */
	private array $files = [];
	/** @var array<string, mixed> */
	private array $cacheData = [];
	private SpriteStore $store;

	protected function setUp(): void {
		$this->http = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->http);

		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('fileExists')->willReturnCallback(fn (string $name): bool => isset($this->files[$name]));
		$folder->method('getFile')->willReturnCallback(function (string $name): ISimpleFile {
			$file = $this->createMock(ISimpleFile::class);
			$file->method('getContent')->willReturn($this->files[$name]);
			return $file;
		});
		$folder->method('newFile')->willReturnCallback(function (string $name, string $content): ISimpleFile {
			$this->files[$name] = $content;
			return $this->createMock(ISimpleFile::class);
		});
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new NotFoundException());
		$appData->method('newFolder')->willReturn($folder);

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key) => $this->cacheData[$key] ?? null);
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
			$this->cacheData[$key] = $value;
			return true;
		});
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$this->store = new SpriteStore($appData, $clientService, $cacheFactory, $this->createMock(LoggerInterface::class));
	}

	private function response(int $status, string $body): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		return $response;
	}

	public function testDownloadsASpriteOnceAndKeepsIt(): void {
		$this->http->expects($this->once())->method('get')
			->with(SpriteStore::ASSET_URL . 'head_0.png')
			->willReturn($this->response(200, self::PNG));

		$this->assertSame(['content' => self::PNG, 'mime' => 'image/png'], $this->store->get('head_0.png'));
		$this->assertSame(['content' => self::PNG, 'mime' => 'image/png'], $this->store->get('head_0.png'));
		$this->assertSame(['head_0.png' => self::PNG], $this->files);
	}

	public function testServesAnimatedSpritesAsGif(): void {
		$this->http->method('get')->willReturn($this->response(200, 'GIF89a-frames'));

		$this->assertSame('image/gif', $this->store->get('weapon_special_critical.gif')['mime'] ?? null);
	}

	public function testASpriteHabiticaDoesNotHaveIsNotAskedForAgain(): void {
		$this->http->expects($this->once())->method('get')->willReturn($this->response(403, '<Error>AccessDenied</Error>'));

		$this->assertNull($this->store->get('hair_base_99_black.png'));
		$this->assertNull($this->store->get('hair_base_99_black.png'));
		$this->assertSame([], $this->files);
	}

	public function testDoesNotKeepSomethingThatIsNotTheImage(): void {
		$this->http->expects($this->exactly(2))->method('get')->willReturn($this->response(200, '<html>maintenance</html>'));

		$this->assertNull($this->store->get('head_0.png'));
		$this->assertNull($this->store->get('head_0.png'));
		$this->assertSame([], $this->files);
	}

	public function testTriesAgainAfterANetworkFailure(): void {
		$this->http->expects($this->exactly(2))->method('get')
			->willReturnOnConsecutiveCalls($this->throwException(new \RuntimeException('timeout')), $this->response(200, self::PNG));

		$this->assertNull($this->store->get('head_0.png'));
		$this->assertSame(self::PNG, $this->store->get('head_0.png')['content'] ?? null);
	}

	public function testRejectsNamesThatAreNotSprites(): void {
		$this->http->expects($this->never())->method('get');

		$this->expectException(\InvalidArgumentException::class);
		$this->store->get('../config.php');
	}
}
