<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Controller;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Controller\SpriteController;
use OCA\Habitica\Service\SpriteStore;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SpriteControllerTest extends TestCase {
	/** @var SpriteStore&MockObject */
	private SpriteStore $sprites;
	private SpriteController $controller;

	protected function setUp(): void {
		$this->sprites = $this->createMock(SpriteStore::class);
		$this->controller = new SpriteController(Application::APP_ID, $this->createMock(IRequest::class), $this->sprites);
	}

	public function testServesTheSpriteForAWeek(): void {
		$this->sprites->method('get')->with('head_0.png')->willReturn(['content' => 'png-bytes', 'mime' => 'image/png']);

		$response = $this->controller->show('head_0.png');

		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertSame('png-bytes', $response->getData());
		$this->assertSame('image/png', $response->getHeaders()['Content-Type']);
		$this->assertStringContainsString('max-age=604800', $response->getHeaders()['Cache-Control']);
	}

	public function testUnknownSprite(): void {
		$this->sprites->method('get')->willReturn(null);

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->show('nope.png')->getStatus());
	}

	public function testRejectedName(): void {
		$this->sprites->method('get')->willThrowException(new \InvalidArgumentException());

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->show('../x.png')->getStatus());
	}
}
