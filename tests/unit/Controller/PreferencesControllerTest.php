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

		$this->assertFalse($controller->show()->getData()['due_time_reminder']);
		$this->assertTrue($controller->update(true)->getData()['due_time_reminder']);
		$this->assertTrue($controller->update(null)->getData()['due_time_reminder'], 'leaving it out changes nothing');
	}

	public function testDifficultyOverridesAreSavedAndMergedWithTheRest(): void {
		$values = [];
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(function (string $uid, string $app, string $key) use (&$values): string {
			return $values["$uid/$key"] ?? '';
		});
		$config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $value) use (&$values): void {
			$values["$uid/$key"] = $value;
		});
		$controller = new PreferencesController(Application::APP_ID, $this->createMock(IRequest::class), 'alice', new UserPreferences($config));

		$defaults = $controller->show()->getData();
		$this->assertSame(['trivial', 'hard', 'hard', 'hard', 'hard', 'medium', 'easy', 'easy', 'easy', 'easy'], $defaults['from_priority']);
		$this->assertSame(['trivial' => 0, 'easy' => 9, 'medium' => 5, 'hard' => 1], $defaults['to_priority']);

		$from = $defaults['from_priority'];
		$from[0] = 'easy';
		$controller->update(null, $from, null);
		$data = $controller->update(null, null, ['easy' => 7] + $defaults['to_priority'])->getData();

		$this->assertSame('easy', $data['from_priority'][0], 'kept when only the other direction changed');
		$this->assertSame(7, $data['to_priority']['easy']);
	}

	public function testTimezoneFallsBackToTheServerDefault(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('Not/AZone');
		$config->method('getSystemValueString')->willReturn('Europe/Berlin');

		$this->assertSame('Europe/Berlin', (new UserPreferences($config))->timezone('alice')->getName());
	}
}
