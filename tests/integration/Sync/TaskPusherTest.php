<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Integration\Sync;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Habitica\BackgroundJob\SyncUserJob;
use OCA\Habitica\Db\ActivityMapper;
use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CharacterService;
use OCA\Habitica\Service\CreatedTags;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Sync\ChecklistSync;
use OCA\Habitica\Sync\PairSync;
use OCA\Habitica\Sync\SyncGuard;
use OCA\Habitica\Sync\TaskPusher;
use OCA\Habitica\Tasks\TaskListStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Security\ISecureRandom;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;

require_once __DIR__ . '/FakeHabiticaClient.php';

#[Group('DB')]
class TaskPusherTest extends TestCase {
	private const UID = 'habitica-test-pusher';

	private CalDavBackend $backend;
	private SyncedListMapper $syncedLists;
	private LinkMapper $links;
	private FakeHabiticaClient $habitica;
	/** @var IJobList&MockObject */
	private IJobList $jobs;
	private TaskPusher $pusher;
	private int $calendarId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::UID)) {
			$users->createUser(self::UID, 'habitica-test-' . bin2hex(random_bytes(8)));
		}
		$this->backend = Server::get(CalDavBackend::class);
		$db = Server::get(IDBConnection::class);
		$this->syncedLists = new SyncedListMapper($db);
		$this->links = new LinkMapper($db);
		$this->cleanUp();

		$this->calendarId = (int)$this->backend->createCalendar('principals/users/' . self::UID, 'tasks', [
			'{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VTODO']),
		]);
		$list = new SyncedList();
		$list->setUserId(self::UID);
		$list->setCalendarId($this->calendarId);
		$list->setListTagId('list-tag');
		$list->setListTagName('Tasks');
		$list->setIsDefault(true);
		$list->setCreatedAt(1);
		$list->setFirstSyncedAt(1);
		$this->syncedLists->insert($list);

		$this->habitica = new FakeHabiticaClient();
		$credentials = $this->createMock(CredentialStore::class);
		$credentials->method('get')->willReturn(new Credentials('habitica-id', 'secret'));
		$this->jobs = $this->createMock(IJobList::class);
		$taskLists = new TaskListStore(Server::get(ContainerInterface::class));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);

		$this->pusher = new TaskPusher(
			$this->syncedLists,
			$this->links,
			$taskLists,
			$credentials,
			$this->habitica,
			new PairSync($this->links, $taskLists, new UserPreferences(Server::get(IConfig::class)), $this->syncedLists, new CreatedTags(Server::get(IConfig::class)), $this->activityLog($time), new ChecklistSync($this->links, new TaskListStore(Server::get(ContainerInterface::class)), $time, Server::get(ISecureRandom::class)), $time, Server::get(CharacterService::class)),
			new UserPreferences(Server::get(IConfig::class)),
			$this->activityLog($time),
			Server::get(ILockingProvider::class),
			$this->jobs,
			$this->createMock(LoggerInterface::class),
			Server::get(IDBConnection::class),
		);
	}

	protected function tearDown(): void {
		$this->cleanUp();
		Server::get(IUserManager::class)->get(self::UID)?->delete();
	}

	private function activityLog(ITimeFactory $time): ActivityLog {
		return new ActivityLog(Server::get(ActivityMapper::class), $time, $this->createMock(LoggerInterface::class));
	}

	/**
	 * @return list<string> Type and title of each recorded Activity, oldest first
	 */
	private function activity(): array {
		$entries = [];
		foreach (array_reverse(Server::get(ActivityMapper::class)->findForUser(self::UID, 100, 0)) as $row) {
			$entries[] = $row->getType() . ': ' . $row->getTitle();
		}
		return $entries;
	}

	private function cleanUp(): void {
		foreach ($this->backend->getCalendarsForUser('principals/users/' . self::UID) as $calendar) {
			$this->backend->deleteCalendar($calendar['id'], true);
		}
		$this->syncedLists->deleteForUser(self::UID);
		$this->links->deleteForUser(self::UID);
		Server::get(ActivityMapper::class)->deleteForUser(self::UID);
	}

	private function putTask(string $uid, string $properties, bool $create = true): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VTODO\r\nUID:$uid\r\n"
			. "DTSTAMP:20261202T100000Z\r\n$properties\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
		SyncGuard::enter(self::UID);
		try {
			if ($create) {
				$this->backend->createCalendarObject($this->calendarId, "$uid.ics", $ics);
			} else {
				$this->backend->updateCalendarObject($this->calendarId, "$uid.ics", $ics);
			}
		} finally {
			SyncGuard::leave(self::UID);
		}
	}

	public function testNewTaskBecomesATodoRightAway(): void {
		$this->putTask('a', 'SUMMARY:Buy milk');

		$this->pusher->push($this->calendarId, 'a.ics', false);

		$this->assertCount(1, $this->habitica->todos);
		$todo = array_values($this->habitica->todos)[0];
		$this->assertSame('Buy milk', $todo['text']);
		$this->assertSame(['list-tag'], $todo['tags']);
		$this->assertCount(1, $this->links->findForUser(self::UID));
	}

	public function testANewRecurringTaskWaitsForItsDailyWhileDailiesSync(): void {
		Server::get(IConfig::class)->setUserValue(self::UID, 'habitica', 'dailies', '1');
		try {
			$this->putTask('a', "SUMMARY:Meditate\r\nDTSTART;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY");
			$this->jobs->method('has')->willReturn(false);
			$this->jobs->expects($this->once())->method('add')->with(SyncUserJob::class, ['uid' => self::UID]);

			$this->pusher->push($this->calendarId, 'a.ics', false);

			$this->assertSame([], $this->habitica->todos);
			$this->assertSame([], $this->links->findForUser(self::UID));
		} finally {
			Server::get(IConfig::class)->deleteUserValue(self::UID, 'habitica', 'dailies');
		}
	}

	public function testEditingALinkedTaskUpdatesTheTodo(): void {
		$this->putTask('a', 'SUMMARY:Buy milk');
		$this->pusher->push($this->calendarId, 'a.ics', false);
		$id = (string)array_key_first($this->habitica->todos);

		$this->putTask('a', "SUMMARY:Buy milk\r\nSTATUS:COMPLETED", false);
		$this->pusher->push($this->calendarId, 'a.ics', false);

		$this->assertSame(["up:$id"], $this->habitica->scores);
	}

	public function testChangesToARecurringTaskLinkedToADailyAreLeftToTheFullSync(): void {
		$this->putTask('a', "SUMMARY:Meditate\r\nDTSTART;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY");
		$link = new Link();
		$link->setUserId(self::UID);
		$link->setCalendarId($this->calendarId);
		$link->setObjectUri('a.ics');
		$link->setTaskUid('a');
		$link->setHabiticaId('daily-1');
		$link->setHabiticaType(Link::TYPE_DAILY);
		$link->setSyncedAt(1);
		$link->setCreatedAt(1);
		$this->links->insert($link);

		$this->putTask('a', "SUMMARY:Meditate\r\nDTSTART;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY\r\nSTATUS:COMPLETED", false);
		$this->pusher->push($this->calendarId, 'a.ics', false);
		$this->backend->deleteCalendarObject($this->calendarId, 'a.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
		$this->pusher->push($this->calendarId, 'a.ics', true);

		$this->assertSame([], $this->habitica->todos);
		$this->assertSame([], $this->habitica->scores);
		$this->assertSame([], $this->habitica->deleted);
		$this->assertCount(1, $this->links->findForUser(self::UID));
	}

	public function testDeletingALinkedOpenTaskDeletesTheTodo(): void {
		$this->putTask('a', 'SUMMARY:Buy milk');
		$this->pusher->push($this->calendarId, 'a.ics', false);
		$id = (string)array_key_first($this->habitica->todos);

		$this->backend->deleteCalendarObject($this->calendarId, 'a.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
		$this->pusher->push($this->calendarId, 'a.ics', true);

		$this->assertSame([$id], $this->habitica->deleted);
		$this->assertSame([], $this->links->findForUser(self::UID));
	}

	public function testSubtaskChangesReachTheChecklistRightAway(): void {
		$this->putTask('a', 'SUMMARY:Groceries');
		$this->pusher->push($this->calendarId, 'a.ics', false);
		$id = (string)array_key_first($this->habitica->todos);

		$this->putTask('b', "SUMMARY:Milk\r\nRELATED-TO:a");
		$this->pusher->push($this->calendarId, 'b.ics', false);
		$this->assertSame(['add:Milk'], $this->habitica->checklistCalls);

		$this->putTask('b', "SUMMARY:Milk\r\nRELATED-TO:a\r\nSTATUS:COMPLETED", false);
		$this->pusher->push($this->calendarId, 'b.ics', false);
		$this->assertTrue($this->habitica->todos[$id]['checklist'][0]['completed']);

		$this->putTask('c', "SUMMARY:Oat\r\nRELATED-TO:b");
		$this->pusher->push($this->calendarId, 'c.ics', false);
		$this->assertSame("---\n- [x] Milk\n  - [ ] Oat", $this->habitica->todos[$id]['notes'], 'a deeper Subtask lands in the notes');

		$this->backend->deleteCalendarObject($this->calendarId, 'c.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
		$this->backend->deleteCalendarObject($this->calendarId, 'b.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
		$this->pusher->push($this->calendarId, 'b.ics', true);
		$this->assertCount(1, $this->habitica->todos[$id]['checklist'], 'a done item disappearing only drops its Link');
		$this->assertSame([], $this->links->findForParent(self::UID, $id));
		$this->assertSame('', $this->habitica->todos[$id]['notes']);
	}

	public function testWritesMadeBySyncAreIgnored(): void {
		$this->putTask('a', 'SUMMARY:Buy milk');

		SyncGuard::enter(self::UID);
		try {
			$this->pusher->push($this->calendarId, 'a.ics', false);
		} finally {
			SyncGuard::leave(self::UID);
		}

		$this->assertSame([], $this->habitica->todos);
	}

	public function testListAwaitingFirstSyncIsIgnored(): void {
		$list = $this->syncedLists->findForUser(self::UID)[0];
		$list->setFirstSyncedAt(null);
		$this->syncedLists->update($list);
		$this->putTask('a', 'SUMMARY:Buy milk');

		$this->pusher->push($this->calendarId, 'a.ics', false);

		$this->assertSame([], $this->habitica->todos);
	}

	public function testWhenHabiticaCantBeReachedAFullSyncIsQueued(): void {
		$failing = new class extends FakeHabiticaClient {
			public function getTodo(Credentials $credentials, string $todoId): ?array {
				throw new HabiticaException('Habitica rate limit reached', 429);
			}
		};
		$pusher = new TaskPusher(
			$this->syncedLists, $this->links, new TaskListStore(Server::get(ContainerInterface::class)),
			$this->createConfiguredMock(CredentialStore::class, ['get' => new Credentials('id', 'token')]),
			$failing,
			$this->createMock(PairSync::class),
			new UserPreferences(Server::get(IConfig::class)),
			$this->createMock(ActivityLog::class),
			Server::get(ILockingProvider::class),
			$this->jobs,
			$this->createMock(LoggerInterface::class),
			Server::get(IDBConnection::class),
		);
		$this->putTask('a', 'SUMMARY:Buy milk');
		$this->jobs->method('has')->willReturn(false);
		$this->jobs->expects($this->once())->method('add')->with(SyncUserJob::class, ['uid' => self::UID]);

		$pusher->push($this->calendarId, 'a.ics', false);
	}

	public function testAFailedPushNeverTakesTheTasksSaveWithIt(): void {
		$db = Server::get(IDBConnection::class);
		$failing = new class($db) extends FakeHabiticaClient {
			public function __construct(
				private IDBConnection $db,
			) {
				parent::__construct();
			}

			public function createTodo(Credentials $credentials, array $todo): array {
				// A failed statement aborts the transaction it runs in.
				try {
					$this->db->executeQuery('SELECT * FROM habitica_no_such_table');
				} catch (\Exception) {
				}
				throw new HabiticaException('Habitica rate limit reached', 429);
			}
		};
		$pusher = new TaskPusher(
			$this->syncedLists, $this->links, new TaskListStore(Server::get(ContainerInterface::class)),
			$this->createConfiguredMock(CredentialStore::class, ['get' => new Credentials('id', 'token')]),
			$failing,
			new PairSync($this->links, new TaskListStore(Server::get(ContainerInterface::class)), new UserPreferences(Server::get(IConfig::class)), $this->syncedLists, new CreatedTags(Server::get(IConfig::class)), $this->createMock(ActivityLog::class), new ChecklistSync($this->links, new TaskListStore(Server::get(ContainerInterface::class)), $this->createMock(ITimeFactory::class), Server::get(ISecureRandom::class)), $this->createMock(ITimeFactory::class), Server::get(CharacterService::class)),
			new UserPreferences(Server::get(IConfig::class)),
			$this->createMock(ActivityLog::class),
			Server::get(ILockingProvider::class),
			$this->jobs,
			$this->createMock(LoggerInterface::class),
			$db,
		);
		$this->putTask('a', 'SUMMARY:Buy milk');
		$this->jobs->method('has')->willReturn(false);
		$this->jobs->expects($this->once())->method('add')->with(SyncUserJob::class, ['uid' => self::UID]);

		$db->beginTransaction();
		try {
			$pusher->push($this->calendarId, 'a.ics', false);
			// The save around the push carries on.
			$this->assertSame(1, (int)$db->executeQuery('SELECT 1')->fetchOne());
		} finally {
			$db->rollBack();
		}
	}
}
