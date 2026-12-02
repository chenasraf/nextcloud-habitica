<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Controller;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Controller\PreferencesController;
use OCA\Habitica\Service\UserPreferences;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

class PreferencesControllerTest extends TestCase {
	public function testReadsAndSavesTheDueTimeReminder(): void {
		$values = [];
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(function (string $uid, string $app, string $key) use (&$values): string {
			return $values["$uid/$key"] ?? '';
		});
		$config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $value) use (&$values): void {
			$values["$uid/$key"] = $value;
		});
		$controller = new PreferencesController(Application::APP_ID, $this->createMock(IRequest::class), 'alice', new UserPreferences($config));

		$this->assertSame(['due_time_reminder' => false], $controller->show()->getData());
		$this->assertSame(['due_time_reminder' => true], $controller->update(true)->getData());
		$this->assertSame(['due_time_reminder' => true], $controller->update(null)->getData(), 'leaving it out changes nothing');
	}

	public function testTimezoneFallsBackToTheServerDefault(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('Not/AZone');
		$config->method('getSystemValueString')->willReturn('Europe/Berlin');

		$this->assertSame('Europe/Berlin', (new UserPreferences($config))->timezone('alice')->getName());
	}
}
