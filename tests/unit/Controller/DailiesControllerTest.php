<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Unit\Controller;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Controller\DailiesController;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Sync\DailyPlan;
use OCA\Habitica\Sync\DailySchedule;
use OCA\Habitica\Sync\SyncResult;
use OCA\Habitica\Sync\SyncRunner;
use OCA\Habitica\Sync\TaskFields;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Tasks\TaskListStore;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSException;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DailiesControllerTest extends TestCase {
	/** @var SyncRunner&MockObject */
	private SyncRunner $runner;
	/** @var UserPreferences&MockObject */
	private UserPreferences $preferences;
	/** @var LinkMapper&MockObject */
	private LinkMapper $links;
	private DailiesController $controller;

	protected function setUp(): void {
		$this->runner = $this->createMock(SyncRunner::class);
		$this->preferences = $this->createMock(UserPreferences::class);
		$this->links = $this->createMock(LinkMapper::class);
		$taskLists = $this->createMock(TaskListStore::class);
		$taskLists->method('writableTaskLists')->willReturn([['id' => 7, 'name' => 'Home', 'color' => null, 'shared' => false]]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new DailiesController(Application::APP_ID, $this->createMock(IRequest::class), 'alice', $this->runner, $this->preferences, $this->links, $taskLists, $l10n);
	}

	public function testPreviewNamesTheListsInvolved(): void {
		$list = new SyncedList();
		$list->setCalendarId(7);
		$daily = ['id' => 'd2', 'text' => 'Stretch', 'frequency' => 'daily', 'everyX' => 1, 'startDate' => '2026-10-01T00:00:00.000Z'];
		$schedule = DailySchedule::fromDaily($daily, 0);
		$this->assertNotNull($schedule);
		$this->runner->method('previewDailies')->with('alice')->willReturn(new DailyPlan(
			[['task' => new NextcloudTask(7, 'm.ics', 'm', new TaskFields('Meditate'), false, false, null, 0, null, true), 'dailyId' => 'd1']],
			[['daily' => $daily, 'schedule' => $schedule, 'list' => $list]],
			[['id' => 'd3', 'text' => 'Paused']],
			[['task' => new NextcloudTask(7, 'p.ics', 'p', new TaskFields('Pay rent'), false, false, null, 0, null, true), 'schedule' => $schedule, 'approximate' => true]],
		));

		$this->assertSame([
			'matched' => [['title' => 'Meditate', 'list' => 'Home']],
			'to_nextcloud' => [['title' => 'Stretch', 'list' => 'Home']],
			'to_habitica' => [['title' => 'Pay rent', 'list' => 'Home', 'approximate' => true]],
			'replaced' => [],
			'never_due' => ['Paused'],
		], $this->controller->preview()->getData());
	}

	public function testTurningOnSavesTheChoiceAndSyncs(): void {
		$this->preferences->expects($this->once())->method('setDailies')->with('alice', true);
		$this->runner->expects($this->once())->method('run')->with('alice')->willReturn(new SyncResult());

		$this->assertTrue($this->controller->enable()->getData()['result']['ran']);
	}

	public function testTurningOnReportsAnUnreachableHabitica(): void {
		$this->runner->method('run')->willThrowException(new HabiticaException('down', 503));

		try {
			$this->controller->enable();
			$this->fail('Expected OCSException');
		} catch (OCSException $e) {
			$this->assertSame(Http::STATUS_BAD_GATEWAY, $e->getCode());
		}
	}

	public function testTurningOffForgetsDailyLinksOnly(): void {
		$this->preferences->expects($this->once())->method('setDailies')->with('alice', false);
		$this->links->expects($this->once())->method('deleteDailiesForUser')->with('alice');
		$this->links->expects($this->never())->method('deleteForUser');

		$this->assertSame(['dailies' => false], $this->controller->disable()->getData());
	}
}
