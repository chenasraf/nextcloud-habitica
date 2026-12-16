<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\Integration\Sync;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Habitica\Db\ActivityMapper;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\CharacterService;
use OCA\Habitica\Service\CreatedTags;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Sync\ChecklistSync;
use OCA\Habitica\Sync\DailySchedule;
use OCA\Habitica\Sync\DailySync;
use OCA\Habitica\Sync\PairSync;
use OCA\Habitica\Sync\SyncRunner;
use OCA\Habitica\Sync\TaskMapper;
use OCA\Habitica\Tasks\TaskListStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Security\ISecureRandom;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;

require_once __DIR__ . '/FakeHabiticaClient.php';

#[Group('DB')]
class SyncRunnerTest extends TestCase {
	private const UID = 'habitica-test-runner';
	/** Friday 2027-01-15 08:00 UTC */
	private const NOW = 1_800_000_000;

	private CalDavBackend $backend;
	private SyncedListMapper $syncedLists;
	private LinkMapper $links;
	private FakeHabiticaClient $habitica;
	private int $calendarId;
	private int $otherCalendarId;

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

		$this->calendarId = $this->createCalendar('tasks');
		$this->otherCalendarId = $this->createCalendar('not-synced');
		$this->habitica = new FakeHabiticaClient();

		$list = new SyncedList();
		$list->setUserId(self::UID);
		$list->setCalendarId($this->calendarId);
		$list->setListTagId('list-tag');
		$list->setListTagName('Tasks');
		$list->setIsDefault(true);
		$list->setCreatedAt(1);
		$list->setFirstSyncedAt(1);
		$this->syncedLists->insert($list);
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
		Server::get(IConfig::class)->deleteUserValue(self::UID, 'habitica', 'last_sync_at');
		Server::get(IConfig::class)->deleteUserValue(self::UID, 'habitica', 'last_sync_error');
		Server::get(IConfig::class)->deleteUserValue(self::UID, 'habitica', 'due_time_reminder');
		Server::get(IConfig::class)->deleteUserValue(self::UID, 'habitica', 'created_tags');
		Server::get(IConfig::class)->deleteUserValue(self::UID, 'habitica', 'dailies');
		Server::get(IConfig::class)->deleteUserValue(self::UID, 'habitica', 'move_missed');
		Server::get(IConfig::class)->deleteUserValue(self::UID, 'habitica', 'note_missed');
		Server::get(IConfig::class)->setUserValue(self::UID, 'core', 'timezone', 'Asia/Jerusalem');
	}

	private function createCalendar(string $uri): int {
		return (int)$this->backend->createCalendar('principals/users/' . self::UID, $uri, [
			'{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VTODO']),
		]);
	}

	private function addTask(int $calendarId, string $uid, string $properties): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VTODO\r\nUID:$uid\r\n"
			. "DTSTAMP:20261202T100000Z\r\n$properties\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
		$this->backend->createCalendarObject($calendarId, $uid . '.ics', $ics);
	}

	private function runner(?ILockingProvider $locking = null, int $now = self::NOW): SyncRunner {
		$credentials = $this->createMock(CredentialStore::class);
		$credentials->method('get')->willReturn(new Credentials('habitica-id', 'secret'));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn($now);
		$pairs = new PairSync($this->links, new TaskListStore(Server::get(ContainerInterface::class)), new UserPreferences(Server::get(IConfig::class)), $this->syncedLists, new CreatedTags(Server::get(IConfig::class)), $this->activityLog($time), new ChecklistSync($this->links, new TaskListStore(Server::get(ContainerInterface::class)), $time, Server::get(ISecureRandom::class)), $time, Server::get(CharacterService::class));
		return new SyncRunner(
			$credentials,
			$this->syncedLists,
			$this->links,
			new TaskListStore(Server::get(ContainerInterface::class)),
			$this->habitica,
			$locking ?? Server::get(ILockingProvider::class),
			Server::get(IConfig::class),
			$time,
			Server::get(ISecureRandom::class),
			$pairs,
			new UserPreferences(Server::get(IConfig::class)),
			$this->activityLog($time),
			$this->createMock(LoggerInterface::class),
			new DailySync($pairs, new ChecklistSync($this->links, new TaskListStore(Server::get(ContainerInterface::class)), $time, Server::get(ISecureRandom::class)), $this->links, new TaskListStore(Server::get(ContainerInterface::class)), new UserPreferences(Server::get(IConfig::class)), $this->activityLog($time), $time, Server::get(ISecureRandom::class), $this->createMock(LoggerInterface::class)),
		);
	}

	/**
	 * @return list<string>
	 */
	private function todoTitles(): array {
		$titles = array_map(fn (array $todo) => (string)$todo['text'], array_values($this->habitica->todos));
		sort($titles);
		return $titles;
	}

	public function testOpenTasksBecomeTaggedTodos(): void {
		$this->addTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nDESCRIPTION:Two litres");
		$this->addTask($this->calendarId, 'b', 'SUMMARY:Call mum');

		$result = $this->runner()->run(self::UID);

		$this->assertSame(2, $result->createdInHabitica);
		$this->assertSame(['Buy milk', 'Call mum'], $this->todoTitles());
		foreach ($this->habitica->todos as $todo) {
			$this->assertSame(['list-tag'], $todo['tags']);
		}
		$this->assertCount(2, $this->links->findForUser(self::UID));
		$this->assertSame(1_800_000_000, $this->runner()->lastSyncAt(self::UID));
	}

	public function testRunningAgainCreatesNothingNew(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');

		$this->runner()->run(self::UID);
		$second = $this->runner()->run(self::UID);

		$this->assertSame(0, $second->createdInHabitica);
		$this->assertCount(1, $this->habitica->todos);
	}

	public function testSkipsCompletedCancelledUntitledSubtasksAndUnsyncedLists(): void {
		$this->addTask($this->calendarId, 'done', "SUMMARY:Done\r\nSTATUS:COMPLETED");
		$this->addTask($this->calendarId, 'cancelled', "SUMMARY:Cancelled\r\nSTATUS:CANCELLED");
		$this->addTask($this->calendarId, 'untitled', 'DESCRIPTION:no title');
		$this->addTask($this->calendarId, 'child', "SUMMARY:Child\r\nRELATED-TO:parent");
		$this->addTask($this->otherCalendarId, 'elsewhere', 'SUMMARY:Elsewhere');

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->createdInHabitica);
		$this->assertSame([], $this->habitica->todos);
	}

	public function testTodoAlreadyCreatedForTheTaskIsLinkedNotDuplicated(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->habitica->todos['existing'] = ['id' => 'existing', 'text' => 'Buy milk', 'alias' => TaskMapper::alias('a')];

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->createdInHabitica);
		$this->assertSame(1, $result->linked);
		$this->assertSame('existing', $this->links->findForUser(self::UID)[0]->getHabiticaId());
	}

	public function testOneFailingTaskDoesNotStopTheRest(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Too long');
		$this->addTask($this->calendarId, 'b', 'SUMMARY:Fine');
		$this->habitica->failingTitles = ['Too long'];

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->createdInHabitica);
		$this->assertSame(1, $result->failed);
		$this->assertStringContainsString('Too long', $result->errors[0]);

		$this->habitica->failingTitles = [];
		$retry = $this->runner()->run(self::UID);
		$this->assertSame(1, $retry->createdInHabitica, 'the failed task is tried again next time');
	}

	private function syncSecondList(bool $pending = false): int {
		$calendarId = $this->createCalendar('work');
		$list = new SyncedList();
		$list->setUserId(self::UID);
		$list->setCalendarId($calendarId);
		$list->setListTagId('work-tag');
		$list->setListTagName('Work');
		$list->setIsDefault(false);
		$list->setCreatedAt(2);
		$list->setFirstSyncedAt($pending ? null : 2);
		$this->syncedLists->insert($list);
		return $calendarId;
	}

	public function testListAwaitingFirstSyncIsLeftAlone(): void {
		$work = $this->syncSecondList(pending: true);
		$this->addTask($work, 'a', 'SUMMARY:Report');
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Slides', 'tags' => ['work-tag']];

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->createdInHabitica);
		$this->assertSame(0, $result->createdInNextcloud);
		$this->assertSame(['Report'], $this->taskTitles($work));
		$this->assertCount(1, $this->habitica->todos);
	}

	public function testPreviewMatchesWhatConfirmingDoes(): void {
		$work = $this->syncSecondList(pending: true);
		$this->addTask($work, 'a', 'SUMMARY:Report');
		$this->addTask($work, 'b', 'SUMMARY:Slides');
		$this->addTask($work, 'c', "SUMMARY:Old\r\nSTATUS:COMPLETED");
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Report', 'tags' => ['work-tag']];
		$this->habitica->todos['h2'] = ['id' => 'h2', 'text' => 'Budget', 'tags' => ['work-tag']];

		$plan = $this->runner()->preview(self::UID);
		$this->assertSame(['h1'], array_column($plan->matches, 'todoId'));
		$this->assertSame(['Slides'], array_map(fn ($t) => $t->fields->title, $plan->toHabitica));
		$this->assertCount(1, $plan->toNextcloud);
		$this->assertSame([], $this->links->findForUser(self::UID), 'previewing changes nothing');

		$result = $this->runner()->run(self::UID, true);

		$this->assertSame(1, $result->linked);
		$this->assertSame(1, $result->createdInHabitica);
		$this->assertSame(1, $result->createdInNextcloud);
		$this->assertSame(['Budget', 'Old', 'Report', 'Slides'], $this->taskTitles($work));
		$this->assertSame(['Budget', 'Report', 'Slides'], $this->todoTitles());
		foreach ($this->syncedLists->findForUser(self::UID) as $list) {
			$this->assertNotNull($list->getFirstSyncedAt());
		}
		$this->assertSame([], $this->runner()->preview(self::UID)->matches);
	}

	/**
	 * @return list<string>
	 */
	private function taskTitles(int $calendarId): array {
		$titles = array_map(fn ($task) => $task->fields->title, (new TaskListStore(Server::get(ContainerInterface::class)))->tasks($calendarId));
		sort($titles);
		return $titles;
	}

	public function testUntaggedTodoBecomesATaskInTheDefaultList(): void {
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Water plants', 'notes' => 'Balcony too', 'tags' => []];

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->createdInNextcloud);
		$tasks = (new TaskListStore(Server::get(ContainerInterface::class)))->tasks($this->calendarId);
		$this->assertCount(1, $tasks);
		$this->assertSame('Water plants', $tasks[0]->fields->title);
		$this->assertSame('Balcony too', $tasks[0]->fields->notes);
		$this->assertTrue($tasks[0]->isOpen());
		$this->assertSame('h1', $this->links->findForUser(self::UID)[0]->getHabiticaId());
	}

	public function testListTagPlacesTheTask(): void {
		$work = $this->syncSecondList();
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Report', 'tags' => ['unrelated', 'work-tag']];
		$this->habitica->todos['h2'] = ['id' => 'h2', 'text' => 'Laundry', 'tags' => ['unrelated']];

		$this->runner()->run(self::UID);

		$this->assertSame(['Report'], $this->taskTitles($work));
		$this->assertSame(['Laundry'], $this->taskTitles($this->calendarId));
	}

	public function testRetaggingMovesTheTask(): void {
		$work = $this->syncSecondList();
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Report', 'tags' => ['list-tag']];
		$this->runner()->run(self::UID);
		$this->assertSame(['Report'], $this->taskTitles($this->calendarId));

		$this->habitica->todos['h1']['tags'] = ['work-tag'];
		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->moved);
		$this->assertSame([], $this->taskTitles($this->calendarId));
		$this->assertSame(['Report'], $this->taskTitles($work));
		$this->assertSame($work, $this->links->findForUser(self::UID)[0]->getCalendarId());
		$this->assertSame(0, $this->runner()->run(self::UID)->moved, 'nothing moves once it is in place');
	}

	public function testRemovingTheListTagLeavesTheTaskWhereItIs(): void {
		$work = $this->syncSecondList();
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Report', 'tags' => ['work-tag']];
		$this->runner()->run(self::UID);

		$this->habitica->todos['h1']['tags'] = [];
		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->moved);
		$this->assertSame(['Report'], $this->taskTitles($work));
	}

	public function testTodosAreImportedOnlyOnce(): void {
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Water plants', 'tags' => []];

		$this->runner()->run(self::UID);
		$second = $this->runner()->run(self::UID);

		$this->assertSame(0, $second->createdInNextcloud);
		$this->assertSame(0, $second->createdInHabitica, 'the imported task is not sent back');
		$this->assertCount(1, $this->habitica->todos);
		$this->assertSame(['Water plants'], $this->taskTitles($this->calendarId));
	}

	public function testUnlinkedTodoCreatedForATaskIsNotImported(): void {
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Gone', 'alias' => TaskMapper::alias('deleted-task'), 'tags' => ['list-tag']];

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->createdInNextcloud);
		$this->assertSame([], $this->taskTitles($this->calendarId));
	}

	private function editTask(int $calendarId, string $uid, string $properties): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VTODO\r\nUID:$uid\r\n"
			. "DTSTAMP:20261202T100000Z\r\n$properties\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
		$this->backend->updateCalendarObject($calendarId, $uid . '.ics', $ics);
	}

	private function onlyTodoId(): string {
		$ids = array_merge(array_keys($this->habitica->todos), array_keys($this->habitica->completed));
		$this->assertCount(1, $ids);
		return (string)$ids[0];
	}

	private function task(string $uid): \OCA\Habitica\Tasks\NextcloudTask {
		foreach ((new TaskListStore(Server::get(ContainerInterface::class)))->tasks($this->calendarId) as $task) {
			if ($task->uid === $uid) {
				return $task;
			}
		}
		$this->fail("No task $uid");
	}

	public function testTitleChangedInNextcloudReachesHabitica(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->editTask($this->calendarId, 'a', "SUMMARY:Buy oat milk\r\nDESCRIPTION:Two litres");
		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->updatedInHabitica);
		$this->assertSame('Buy oat milk', $this->habitica->todos[$id]['text']);
		$this->assertSame('Two litres', $this->habitica->todos[$id]['notes']);
		$this->assertSame(0, $this->runner()->run(self::UID)->updatedInHabitica, 'nothing echoes back');
	}

	public function testCompletingTheTaskScoresTheTodo(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->editTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nSTATUS:COMPLETED\r\nCOMPLETED:20261202T120000Z");
		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->completedInHabitica);
		$this->assertSame(["up:$id"], $this->habitica->scores);
		$this->assertSame([], $this->runner()->run(self::UID)->errors);
		$this->assertSame(["up:$id"], $this->habitica->scores, 'scored once');
	}

	public function testReopeningTheTaskScoresTheTodoDown(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();
		$this->editTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);

		$this->editTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nSTATUS:NEEDS-ACTION");
		$this->runner()->run(self::UID);

		$this->assertSame(["up:$id", "down:$id"], $this->habitica->scores);
		$this->assertArrayHasKey($id, $this->habitica->todos);
	}

	public function testCompletingTheTodoCompletesTheTask(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->habitica->editInApp($id, ['completed' => true], '2027-01-15T09:00:00.000Z');
		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->updatedInNextcloud);
		$this->assertTrue($this->task('a')->completed);
		$this->assertSame([], $this->habitica->scores, 'completing on the Habitica side is not scored again');
		$this->assertSame(['added_to_habitica: Buy milk', 'completed_from_habitica: Buy milk'], $this->activity());
	}

	public function testEditsOnBothSidesToDifferentFieldsBothSurvive(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->editTask($this->calendarId, 'a', 'SUMMARY:Buy oat milk');
		$this->habitica->editInApp($id, ['notes' => 'From the corner shop'], '2027-01-15T09:00:00.000Z');
		$this->runner()->run(self::UID);

		$this->assertSame('Buy oat milk', $this->habitica->todos[$id]['text']);
		$this->assertSame('Buy oat milk', $this->task('a')->fields->title);
		$this->assertSame('From the corner shop', $this->task('a')->fields->notes);
	}

	public function testConflictGoesToTheLatestEdit(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->editTask($this->calendarId, 'a', 'SUMMARY:Buy oat milk');
		// Habitica's edit is stamped far in the future, so it is the most recent.
		$this->habitica->editInApp($id, ['text' => 'Buy soy milk'], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);

		$this->assertSame('Buy soy milk', $this->task('a')->fields->title);
		$this->assertSame('Buy soy milk', $this->habitica->todos[$id]['text']);
	}

	private function deleteTask(int $calendarId, string $uid): void {
		$this->backend->deleteCalendarObject($calendarId, $uid . '.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
	}

	public function testImportedTodoIsNotMistakenForADeletedTask(): void {
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Water plants', 'tags' => []];

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->createdInNextcloud);
		$this->assertSame([], $this->habitica->deleted);
		$this->assertSame(0, $this->runner()->run(self::UID)->unlinked);
		$this->assertSame([], $this->habitica->deleted);
	}

	public function testMovedTaskIsNotMistakenForADeletedTask(): void {
		$work = $this->syncSecondList();
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Report', 'tags' => ['list-tag']];
		$this->runner()->run(self::UID);

		$this->habitica->todos['h1']['tags'] = ['work-tag'];
		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->moved);
		$this->assertSame([], $this->habitica->deleted);
		$this->runner()->run(self::UID);
		$this->assertSame([], $this->habitica->deleted);
		$this->assertSame(['Report'], $this->taskTitles($work));
	}

	public function testDeletingAnOpenTaskDeletesItsTodo(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->deleteTask($this->calendarId, 'a');
		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->deletedInHabitica);
		$this->assertSame([$id], $this->habitica->deleted);
		$this->assertSame([], $this->links->findForUser(self::UID));
	}

	public function testDeletingAnOpenTodoTrashesItsTask(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		unset($this->habitica->todos[$this->onlyTodoId()]);

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->deletedInNextcloud);
		$this->assertSame([], $this->taskTitles($this->calendarId));
		$this->assertSame([], $this->links->findForUser(self::UID));
	}

	public function testClearedCompletedTodoLeavesTheTask(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();
		$this->habitica->editInApp($id, ['completed' => true], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);
		$this->assertTrue($this->task('a')->completed);

		unset($this->habitica->completed[$id]);
		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->deletedInNextcloud);
		$this->assertSame(1, $result->unlinked);
		$this->assertSame(['Buy milk'], $this->taskTitles($this->calendarId));
		$this->assertSame(0, $this->runner()->run(self::UID)->createdInHabitica, 'the completed task is not sent back');
	}

	public function testDeletingACompletedTaskLeavesTheTodo(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();
		$this->editTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);

		$this->deleteTask($this->calendarId, 'a');
		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->deletedInHabitica);
		$this->assertSame(1, $result->unlinked);
		$this->assertArrayHasKey($id, $this->habitica->completed);
	}

	public function testOlderCompletionsHabiticaNoLongerListsAreStillFound(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();
		$this->habitica->archived[$id] = ['completed' => true, 'updatedAt' => '2099-01-01T00:00:00.000Z'] + $this->habitica->todos[$id];
		unset($this->habitica->todos[$id]);

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->deletedInNextcloud);
		$this->assertTrue($this->task('a')->completed);
	}

	public function testListThatStoppedSyncingKeepsItsTodos(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$this->syncedLists->deleteForUser(self::UID);

		$this->deleteTask($this->calendarId, 'a');
		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->deleted);
	}

	public function testDeletedListKeepsItsTodos(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);

		$this->backend->deleteCalendar($this->calendarId);
		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->deleted);
	}

	public function testFailureIsRecordedUntilASyncSucceeds(): void {
		$this->habitica->failure = new \OCA\Habitica\Habitica\InvalidCredentialsException('nope', 401);
		try {
			$this->runner()->run(self::UID);
			$this->fail('Expected the sync to fail');
		} catch (\OCA\Habitica\Habitica\InvalidCredentialsException) {
		}
		$this->assertSame(['code' => 'invalid_credentials', 'at' => 1_800_000_000], $this->runner()->lastError(self::UID));

		$this->habitica->failure = new \OCA\Habitica\Habitica\HabiticaException('down', 503);
		try {
			$this->runner()->run(self::UID);
		} catch (\OCA\Habitica\Habitica\HabiticaException) {
		}
		$this->assertSame('unreachable', $this->runner()->lastError(self::UID)['code'] ?? null);

		$this->habitica->failure = null;
		$this->runner()->run(self::UID);
		$this->assertNull($this->runner()->lastError(self::UID));
	}

	public function testDueDayAndRemindersReachHabitica(): void {
		$this->addTask($this->calendarId, 'a', "SUMMARY:Pay rent\r\nDUE;TZID=Asia/Jerusalem:20261205T233000\r\n"
			. "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;RELATED=END:-PT1H\r\nEND:VALARM");

		$this->runner()->run(self::UID);

		$todo = $this->habitica->todos[$this->onlyTodoId()];
		$this->assertSame('2026-12-04T22:00:00.000Z', $todo['date'], 'midnight of the 5th in Jerusalem');
		$this->assertSame('2026-12-05T20:30:00.000Z', $todo['reminders'][0]['time']);
	}

	public function testHabiticaDateChangeKeepsTheDueTime(): void {
		$this->addTask($this->calendarId, 'a', "SUMMARY:Pay rent\r\nDUE;TZID=Asia/Jerusalem:20261205T233000");
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->habitica->editInApp($id, ['date' => '2026-12-07T22:00:00.000Z'], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);

		$task = $this->task('a');
		$this->assertSame('2026-12-08', $task->fields->due);
		$this->assertSame('2026-12-08T21:30:00Z', $task->dueTime, 'still 23:30 in Jerusalem');
		$this->assertSame(0, $this->runner()->run(self::UID)->updatedInHabitica, 'settled');
	}

	public function testReminderAddedInHabiticaReachesTheTask(): void {
		$this->addTask($this->calendarId, 'a', "SUMMARY:Pay rent\r\nDUE;VALUE=DATE:20261205");
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->habitica->editInApp($id, ['reminders' => [['id' => 'r1', 'time' => '2026-12-05T06:00:00.000Z']]], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);

		$this->assertSame(['2026-12-05T06:00:00Z'], $this->task('a')->fields->reminders);
	}

	public function testDueTimeReminderIsAddedButNeverSyncedBack(): void {
		Server::get(IConfig::class)->setUserValue(self::UID, 'habitica', 'due_time_reminder', '1');
		$this->addTask($this->calendarId, 'a', "SUMMARY:Pay rent\r\nDUE:20261205T140000Z");

		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();
		$this->assertSame('2026-12-05T14:00:00.000Z', $this->habitica->todos[$id]['reminders'][0]['time']);

		$this->runner()->run(self::UID);
		$this->assertSame([], $this->task('a')->fields->reminders, 'the task gets no alarm from it');

		$this->editTask($this->calendarId, 'a', "SUMMARY:Pay rent\r\nDUE:20261205T160000Z");
		$this->runner()->run(self::UID);
		$this->assertSame(['2026-12-05T16:00:00.000Z'], array_column($this->habitica->todos[$id]['reminders'], 'time'), 'it follows the due time');

		$this->editTask($this->calendarId, 'a', "SUMMARY:Pay rent\r\nDUE:20261205T160000Z\r\n"
			. "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;VALUE=DATE-TIME:20261205T120000Z\r\nEND:VALARM");
		$this->runner()->run(self::UID);
		$this->assertSame(['2026-12-05T12:00:00.000Z'], array_column($this->habitica->todos[$id]['reminders'], 'time'), 'a real reminder replaces it');
	}

	public function testPriorityAndDifficultyStayInStepWithoutLossyRewrites(): void {
		$this->addTask($this->calendarId, 'a', "SUMMARY:Report\r\nPRIORITY:3");
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();
		$this->assertSame(2.0, $this->habitica->todos[$id]['priority'], 'priority 3 is Hard');

		$this->editTask($this->calendarId, 'a', "SUMMARY:Report\r\nPRIORITY:4");
		$this->habitica->updates = [];
		$this->runner()->run(self::UID);
		$this->assertSame([], $this->habitica->updates, 'still Hard, so nothing to write');

		$this->habitica->editInApp($id, ['priority' => 1], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);
		$this->assertStringContainsString('PRIORITY:9', (string)$this->backend->getCalendarObject($this->calendarId, 'a.ics')['calendardata'], 'Easy comes back as priority 9');
	}

	/**
	 * @return list<string>
	 */
	private function tagNames(string $todoId): array {
		$names = [];
		foreach ($this->habitica->todos[$todoId]['tags'] as $id) {
			foreach ($this->habitica->tags as $tag) {
				if ($tag['id'] === $id) {
					$names[] = $tag['name'];
				}
			}
		}
		sort($names);
		return $names;
	}

	public function testCategoriesBecomeTagsAlongsideTheListTag(): void {
		$this->habitica->tags = [['id' => 'list-tag', 'name' => 'Tasks'], ['id' => 'mine', 'name' => 'Errands']];
		$this->addTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nCATEGORIES:Errands,Shopping");

		$this->runner()->run(self::UID);

		$id = $this->onlyTodoId();
		$this->assertSame(['Errands', 'Shopping', 'Tasks'], $this->tagNames($id));
		$this->assertContains('list-tag', $this->habitica->todos[$id]['tags']);
		$this->assertCount(3, $this->habitica->tags, 'Errands was reused, only Shopping was created');
		$this->assertSame(0, $this->runner()->run(self::UID)->updatedInHabitica, 'settled');
	}

	public function testTagsAddedInHabiticaBecomeCategoriesButNotTheListTag(): void {
		$this->habitica->tags = [['id' => 'list-tag', 'name' => 'Tasks'], ['id' => 'health', 'name' => 'Health']];
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Run');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->habitica->editInApp($id, ['tags' => ['list-tag', 'health']], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);

		$this->assertSame(['Health'], $this->task('a')->fields->categories);
	}

	public function testRemovingACategoryKeepsTheListTag(): void {
		$this->habitica->tags = [['id' => 'list-tag', 'name' => 'Tasks']];
		$this->addTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nCATEGORIES:Errands");
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->editTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);

		$this->assertSame(['list-tag'], $this->habitica->todos[$id]['tags']);
	}

	/**
	 * @return list<string> Each Checklist Item as "[x] text" or "[ ] text"
	 */
	private function checklist(string $todoId): array {
		$todo = $this->habitica->todos[$todoId] ?? $this->habitica->completed[$todoId];
		return array_map(fn (array $item): string => ($item['completed'] ? '[x] ' : '[ ] ') . $item['text'], $todo['checklist'] ?? []);
	}

	private function itemId(string $todoId, string $text): string {
		foreach ($this->habitica->todos[$todoId]['checklist'] ?? [] as $item) {
			if ($item['text'] === $text) {
				return $item['id'];
			}
		}
		$this->fail("No Checklist Item $text");
	}

	public function testFirstLevelSubtasksBecomeChecklistItems(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Groceries');
		$this->addTask($this->calendarId, 'b', "SUMMARY:Milk\r\nRELATED-TO:a");
		$this->addTask($this->calendarId, 'c', "SUMMARY:Eggs\r\nRELATED-TO:a\r\nSTATUS:COMPLETED");

		$this->runner()->run(self::UID);

		$id = $this->onlyTodoId();
		// The task list returns Subtasks in no particular order, and the checklist follows it.
		$this->assertEqualsCanonicalizing(['[ ] Milk', '[x] Eggs'], $this->checklist($id));
		$this->runner()->run(self::UID);
		$this->assertCount(2, $this->checklist($id), 'settled');
	}

	public function testChecklistChangesInHabiticaReachTheSubtasks(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Groceries');
		$this->addTask($this->calendarId, 'b', "SUMMARY:Milk\r\nRELATED-TO:a");
		$this->addTask($this->calendarId, 'c', "SUMMARY:Eggs\r\nRELATED-TO:a");
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$checklist = $this->habitica->todos[$id]['checklist'];
		$checklist[0]['completed'] = true;
		$checklist[1]['text'] = 'Free-range eggs';
		$checklist[] = ['id' => 'new-item', 'text' => 'Bread', 'completed' => false];
		$this->habitica->editInApp($id, ['checklist' => $checklist], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);

		$this->assertTrue($this->task('b')->fields->completed);
		$this->assertSame('Free-range eggs', $this->task('c')->fields->title);
		$titles = $this->taskTitles($this->calendarId);
		sort($titles);
		$this->assertSame(['Bread', 'Free-range eggs', 'Groceries', 'Milk'], $titles);
		$this->assertSame(0, $this->runner()->run(self::UID)->updatedInHabitica, 'settled');
	}

	public function testSubtaskChangesInNextcloudReachTheChecklist(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Groceries');
		$this->addTask($this->calendarId, 'b', "SUMMARY:Milk\r\nRELATED-TO:a");
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->editTask($this->calendarId, 'b', "SUMMARY:Oat milk\r\nRELATED-TO:a\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);

		$this->assertSame(['[x] Oat milk'], $this->checklist($id));
	}

	public function testRemovingAnOpenItemRemovesItsCounterpart(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Groceries');
		$this->addTask($this->calendarId, 'b', "SUMMARY:Milk\r\nRELATED-TO:a");
		$this->addTask($this->calendarId, 'c', "SUMMARY:Eggs\r\nRELATED-TO:a");
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->backend->deleteCalendarObject($this->calendarId, 'b.ics', forceDeletePermanently: true);
		$checklist = array_values(array_filter($this->habitica->todos[$id]['checklist'], fn (array $item) => $item['text'] !== 'Eggs'));
		$this->habitica->editInApp($id, ['checklist' => $checklist], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);

		$this->assertSame([], $this->checklist($id));
		$this->assertSame(['Groceries'], $this->taskTitles($this->calendarId));
	}

	public function testDeeperSubtasksGoInTheNotesAndNeverComeBack(): void {
		$this->addTask($this->calendarId, 'a', "SUMMARY:Move house\r\nDESCRIPTION:By Friday");
		$this->addTask($this->calendarId, 'b', "SUMMARY:Pack\r\nRELATED-TO:a");
		$this->addTask($this->calendarId, 'c', "SUMMARY:Books\r\nRELATED-TO:b\r\nSTATUS:COMPLETED");
		$this->addTask($this->calendarId, 'd', "SUMMARY:Paperbacks\r\nRELATED-TO:c");

		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->assertSame(['[ ] Pack'], $this->checklist($id));
		$this->assertSame("By Friday\n\n---\n- [ ] Pack\n  - [x] Books\n    - [ ] Paperbacks", $this->habitica->todos[$id]['notes']);

		$this->habitica->editInApp($id, ['notes' => "By Saturday\n\n---\n- [ ] Pack\n  - [x] Books\n    - [ ] Paperbacks"], '2099-01-01T00:00:00.000Z');
		$this->runner()->run(self::UID);
		$this->assertSame('By Saturday', $this->task('a')->fields->notes, 'the outline stays out of the task');

		$this->editTask($this->calendarId, 'd', "SUMMARY:Paperbacks\r\nRELATED-TO:c\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);
		$this->assertSame("By Saturday\n\n---\n- [ ] Pack\n  - [x] Books\n    - [x] Paperbacks", $this->habitica->todos[$id]['notes']);
		$this->assertCount(4, $this->taskTitles($this->calendarId), 'no task was made from the outline');
	}

	public function testMatchingItemsArePairedRatherThanDoubled(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Groceries');
		$this->runner()->run(self::UID);
		$id = $this->onlyTodoId();

		$this->habitica->editInApp($id, ['checklist' => [['id' => 'm', 'text' => 'Milk', 'completed' => false]]], '2099-01-01T00:00:00.000Z');
		$this->addTask($this->calendarId, 'b', "SUMMARY:Milk\r\nRELATED-TO:a");
		$this->runner()->run(self::UID);

		$this->assertSame(['[ ] Milk'], $this->checklist($id));
		$this->assertCount(2, $this->taskTitles($this->calendarId));
		$this->assertSame('m', $this->itemId($id, 'Milk'));
	}

	public function testActivityRecordsWhatSyncDidAndWhatCompletingEarned(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$this->editTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);

		$this->assertSame(['added_to_habitica: Buy milk', 'completed: Buy milk'], $this->activity());
		$completed = Server::get(ActivityMapper::class)->findForUser(self::UID, 1, 0)[0];
		$this->assertSame(12.5, $completed->getExp());
		$this->assertSame(2.3, $completed->getGp());
		$this->assertFalse($completed->getLevelUp());
	}

	public function testALevelUpIsRecordedInsteadOfExperience(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$habitica = new class extends FakeHabiticaClient {
			public function scoreTodo(Credentials $credentials, string $todoId, bool $up): array {
				parent::scoreTodo($credentials, $todoId, $up);
				return ['delta' => 1, 'exp' => 3.0, 'gp' => 52.0, 'lvl' => 4];
			}
		};
		$habitica->todos = $this->habitica->todos;
		$this->habitica = $habitica;
		$this->editTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);

		$completed = Server::get(ActivityMapper::class)->findForUser(self::UID, 1, 0)[0];
		$this->assertTrue($completed->getLevelUp());
		$this->assertNull($completed->getExp());
		$this->assertSame(2.0, $completed->getGp());
	}

	public function testFailedItemsAreRecorded(): void {
		$this->habitica->failingTitles = ['Broken'];
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Broken');

		$this->runner()->run(self::UID);

		$this->assertCount(1, $this->activity());
		$this->assertStringStartsWith('failed: ', $this->activity()[0]);
	}

	public function testOnlyUnusedTagsTheAppCreatedAreRemoved(): void {
		$this->habitica->tags = [['id' => 'list-tag', 'name' => 'Tasks'], ['id' => 'mine', 'name' => 'Unused but mine']];
		$this->addTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nCATEGORIES:Typo,Kept");
		$this->runner()->run(self::UID);
		$this->editTask($this->calendarId, 'a', "SUMMARY:Buy milk\r\nCATEGORIES:Kept");
		$this->runner()->run(self::UID);

		$removed = $this->runner()->tidyTags(self::UID);

		$this->assertSame(1, $removed);
		$names = array_column($this->habitica->tags, 'name');
		sort($names);
		$this->assertSame(['Kept', 'Tasks', 'Unused but mine'], $names);
	}

	public function testConcurrentRunIsSkipped(): void {
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willThrowException(new LockedException('habitica/sync/' . self::UID));
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');

		$result = $this->runner($locking)->run(self::UID);

		$this->assertFalse($result->ran);
		$this->assertSame([], $this->habitica->todos);
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function addDaily(string $id, string $text, array $overrides = []): void {
		$this->habitica->dailies[$id] = array_merge([
			'id' => $id,
			'type' => 'daily',
			'text' => $text,
			'notes' => '',
			'tags' => [],
			'priority' => 1,
			'frequency' => 'weekly',
			'everyX' => 1,
			// Monday 2026-09-21, 23:00 in UTC+2
			'startDate' => '2026-09-21T21:00:00.000Z',
			'repeat' => ['m' => false, 't' => false, 'w' => false, 'th' => true, 'f' => false, 's' => false, 'su' => false],
			'daysOfMonth' => [],
			'weeksOfMonth' => [],
			'completed' => false,
			'createdAt' => '2026-09-22T10:00:00.000Z',
		], $overrides);
	}

	private function turnOnDailies(): void {
		Server::get(IConfig::class)->setUserValue(self::UID, 'habitica', 'dailies', '1');
	}

	/**
	 * @return list<string> The raw VTODO of each task in the synced list
	 */
	private function taskObjects(): array {
		$objects = [];
		foreach ($this->backend->getCalendarObjects($this->calendarId) as $object) {
			$objects[] = (string)($this->backend->getCalendarObject($this->calendarId, $object['uri'])['calendardata'] ?? '');
		}
		return $objects;
	}

	public function testDailiesStayInHabiticaUntilTurnedOn(): void {
		$this->addDaily('d1', 'Therapy');

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->taskObjects());
		$this->assertSame([], $this->links->findForUser(self::UID));
	}

	public function testDailiesBecomeRecurringTasksDueOnTheirNextDay(): void {
		$this->turnOnDailies();
		$this->addDaily('d1', 'Therapy');

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->createdInNextcloud);
		$objects = $this->taskObjects();
		$this->assertCount(1, $objects);
		// Friday 2027-01-15; Therapy is due on Thursdays, with weeks counted from a Monday start.
		$this->assertStringContainsString("RRULE:FREQ=WEEKLY;INTERVAL=1;BYDAY=TH;WKST=MO\r\n", $objects[0]);
		$this->assertStringContainsString("DUE;VALUE=DATE:20270121\r\n", $objects[0]);
		$this->assertStringContainsString("DTSTART;VALUE=DATE:20270121\r\n", $objects[0]);
		$this->assertSame(['Therapy'], $this->taskTitles($this->calendarId));
		$links = $this->links->findForUser(self::UID);
		$this->assertCount(1, $links);
		$this->assertTrue($links[0]->isDaily());
		$this->assertSame('d1', $links[0]->getHabiticaId());
		$this->assertSame(['added_from_habitica: Therapy'], $this->activity());
		$this->assertSame([], $this->habitica->todos);
	}

	public function testTheToDoSyncLeavesDailiesAndTheirTasksAlone(): void {
		$this->turnOnDailies();
		$this->addDaily('d1', 'Therapy');
		$this->runner()->run(self::UID);

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->createdInNextcloud + $result->createdInHabitica + $result->deletedInNextcloud + $result->unlinked);
		$this->assertCount(1, $this->taskObjects());
		$this->assertCount(1, $this->links->findForUser(self::UID));
		$this->assertSame([], $this->habitica->todos);
	}

	public function testADailyDoneTodayComesDueNextTime(): void {
		$this->turnOnDailies();
		$this->addDaily('d1', 'Stretch', ['frequency' => 'daily', 'completed' => true]);

		$this->runner()->run(self::UID);

		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->taskObjects()[0]);
	}

	public function testASameTitledRecurringTaskIsLinkedNotDuplicated(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Therapy\r\nDTSTART;VALUE=DATE:20270121\r\nDUE;VALUE=DATE:20270121\r\nRRULE:FREQ=WEEKLY;BYDAY=TH");
		$this->addDaily('d1', 'Therapy');

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->linked);
		$this->assertSame(0, $result->createdInNextcloud);
		$this->assertCount(1, $this->taskObjects());
		$link = $this->links->findForUser(self::UID)[0];
		$this->assertTrue($link->isDaily());
		$this->assertSame('mine.ics', $link->getObjectUri());
		$this->assertSame([], $this->habitica->todos);
	}

	public function testADailyNeverDueGetsNoTask(): void {
		$this->turnOnDailies();
		$this->addDaily('d1', 'Paused', ['repeat' => ['m' => false]]);

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->taskObjects());
	}

	public function testPreviewShowsWhatTurningDailiesOnWouldDo(): void {
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Therapy\r\nDTSTART;VALUE=DATE:20270121\r\nRRULE:FREQ=WEEKLY;BYDAY=TH");
		$this->addDaily('d1', 'Therapy');
		$this->addDaily('d2', 'Stretch', ['frequency' => 'daily']);

		$plan = $this->runner()->previewDailies(self::UID);

		$this->assertSame(['Therapy'], array_map(fn (array $m) => $m['task']->fields->title, $plan->matches));
		$this->assertSame(['Stretch'], array_map(fn (array $i) => $i['daily']['text'], $plan->toNextcloud));
		$this->assertSame([], $this->links->findForUser(self::UID));
	}

	/**
	 * A Daily due every day, linked to its task, which is due today (Friday 2027-01-15).
	 */
	private function linkedEveryDayDaily(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY");
		// Trivial, as the task has no priority.
		$this->addDaily('d1', 'Stretch', ['frequency' => 'daily', 'priority' => 0.1]);
		$this->runner()->run(self::UID);
		$this->assertCount(1, $this->links->findForUser(self::UID));
	}

	private function mineObject(): string {
		return (string)($this->backend->getCalendarObject($this->calendarId, 'mine.ics')['calendardata'] ?? '');
	}

	public function testTickingADailyMovesItsTaskToTheNextOccurrence(): void {
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['completed'] = true;

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->updatedInNextcloud);
		$ics = $this->mineObject();
		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $ics);
		$this->assertStringContainsString("DTSTART;VALUE=DATE:20270116\r\n", $ics);
		$this->assertStringContainsString("STATUS:NEEDS-ACTION\r\n", $ics);
		$this->assertTrue($this->task('mine')->isOpen());
		$this->assertSame(['completed_from_habitica: Stretch'], $this->activity());
		$this->assertSame([], $this->habitica->todos);
	}

	public function testATickIsAppliedOnce(): void {
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['completed'] = true;
		$this->runner()->run(self::UID);

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->updatedInNextcloud);
		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
		$this->assertSame(['completed_from_habitica: Stretch'], $this->activity());
	}

	public function testUntickingTheSameDayMovesTheTaskBack(): void {
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['completed'] = true;
		$this->runner()->run(self::UID);
		$this->habitica->dailies['d1']['completed'] = false;

		$this->runner()->run(self::UID);

		$this->assertStringContainsString("DUE;VALUE=DATE:20270115\r\n", $this->mineObject());
		$this->assertStringContainsString("DTSTART;VALUE=DATE:20270115\r\n", $this->mineObject());
		$this->habitica->dailies['d1']['completed'] = true;
		$this->runner()->run(self::UID);
		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
	}

	public function testUntickingLeavesATaskMovedSinceAlone(): void {
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['completed'] = true;
		$this->runner()->run(self::UID);
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270120\r\nDUE;VALUE=DATE:20270120\r\nRRULE:FREQ=DAILY");
		$this->habitica->dailies['d1']['completed'] = false;

		$this->runner()->run(self::UID);

		$this->assertStringContainsString("DUE;VALUE=DATE:20270120\r\n", $this->mineObject());
	}

	public function testATickBeforeTheResetCountsForTheDayOfTheLastReset(): void {
		// The last reset was yesterday morning, so a tick now completes Thursday's occurrence.
		$this->habitica->daySettings['lastCron'] = 1_799_992_800 - 86400;
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270114\r\nDUE;VALUE=DATE:20270114\r\nRRULE:FREQ=DAILY");
		$this->addDaily('d1', 'Stretch', ['frequency' => 'daily']);
		$this->runner()->run(self::UID);
		$this->habitica->dailies['d1']['completed'] = true;

		$this->runner()->run(self::UID);

		$this->assertStringContainsString("DUE;VALUE=DATE:20270115\r\n", $this->mineObject());
	}

	public function testATickOnADailyNotDueYetLeavesItsTaskAlone(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Therapy\r\nDTSTART;VALUE=DATE:20270121\r\nDUE;VALUE=DATE:20270121\r\nRRULE:FREQ=WEEKLY;BYDAY=TH");
		$this->addDaily('d1', 'Therapy', ['priority' => 0.1]);
		$this->runner()->run(self::UID);
		$this->habitica->dailies['d1']['completed'] = true;

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->updatedInNextcloud);
		$this->assertStringContainsString("DUE;VALUE=DATE:20270121\r\n", $this->mineObject());
		$this->assertSame([], $this->activity());
	}

	public function testTickingTheTaskInNextcloudScoresItsDaily(): void {
		$this->linkedEveryDayDaily();
		// Nextcloud Tasks moves a ticked recurring task on to its next occurrence.
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=DAILY");

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->completedInHabitica);
		$this->assertSame(['up:d1'], $this->habitica->scores);
		$this->assertTrue($this->habitica->dailies['d1']['completed']);
		$this->assertSame(['completed: Stretch'], $this->activity());
		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
		$this->assertSame([], $this->habitica->todos);
	}

	public function testATickInNextcloudScoresOncePerDay(): void {
		$this->linkedEveryDayDaily();
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=DAILY");
		$this->runner()->run(self::UID);
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270117\r\nDUE;VALUE=DATE:20270117\r\nRRULE:FREQ=DAILY");

		$this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$this->assertSame(['up:d1'], $this->habitica->scores);
		// Habitica's completion doesn't move the task again.
		$this->assertStringContainsString("DUE;VALUE=DATE:20270117\r\n", $this->mineObject());
	}

	public function testTickingThreeOverdueOccurrencesScoresOnce(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270112\r\nDUE;VALUE=DATE:20270112\r\nRRULE:FREQ=DAILY");
		$this->addDaily('d1', 'Stretch', ['frequency' => 'daily']);
		$this->runner()->run(self::UID);
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY");

		$this->runner()->run(self::UID);

		$this->assertSame(['up:d1'], $this->habitica->scores);
	}

	public function testACompletedOccurrenceScoresItsDaily(): void {
		$this->linkedEveryDayDaily();
		// jtx Board and Thunderbird complete the one occurrence instead.
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\n"
			. "BEGIN:VTODO\r\nUID:mine\r\nDTSTAMP:20261202T100000Z\r\nSUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY\r\nEND:VTODO\r\n"
			. "BEGIN:VTODO\r\nUID:mine\r\nDTSTAMP:20261202T100000Z\r\nSUMMARY:Stretch\r\nRECURRENCE-ID;VALUE=DATE:20270115\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nSTATUS:COMPLETED\r\nCOMPLETED:20270115T080000Z\r\nEND:VTODO\r\n"
			. "END:VCALENDAR\r\n";
		$this->backend->updateCalendarObject($this->calendarId, 'mine.ics', $ics);

		$this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$this->assertSame(['up:d1'], $this->habitica->scores);
	}

	public function testACompletedCopyLeftByAClientStaysOutOfHabitica(): void {
		$this->linkedEveryDayDaily();
		// OpenTasks moves the task on and keeps a completed copy of the occurrence.
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=DAILY");
		$this->addTask($this->calendarId, 'copy', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nSTATUS:COMPLETED\r\nCOMPLETED:20270115T080000Z");

		$this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$this->assertSame(['up:d1'], $this->habitica->scores);
		$this->assertSame([], $this->habitica->todos);
		$this->assertSame([], $this->habitica->completed);
		$this->assertCount(1, $this->links->findForUser(self::UID));
	}

	public function testTickedOnBothSidesScoresNothingMore(): void {
		$this->linkedEveryDayDaily();
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=DAILY");
		$this->habitica->dailies['d1']['completed'] = true;

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->scores);
		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
	}

	public function testTheAppsOwnMoveIsNotTakenForATick(): void {
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['completed'] = true;
		$this->runner()->run(self::UID);
		// The next Habitica Day: Habitica's reset has cleared the tick.
		$this->habitica->dailies['d1']['completed'] = false;
		$this->habitica->daySettings['lastCron'] = 1_799_992_800 + 86400;

		$this->runner(null, self::NOW + 86400)->run(self::UID);

		$this->assertSame([], $this->habitica->scores);
	}

	/**
	 * Today's occurrence ticked in Nextcloud while Habitica's reset is still pending: it last ran
	 * yesterday morning.
	 */
	private function tickedBeforeTheReset(): void {
		$this->habitica->daySettings['lastCron'] = 1_799_992_800 - 86400;
		$this->linkedEveryDayDaily();
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=DAILY");
		$this->runner()->run(self::UID);
	}

	public function testATickBeforeHabiticasDayBeginsIsHeld(): void {
		$this->tickedBeforeTheReset();

		$this->assertSame([], $this->habitica->scores);
		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
	}

	public function testAHeldTickScoresOnceTheResetHasRun(): void {
		$this->tickedBeforeTheReset();
		$this->habitica->daySettings['lastCron'] = 1_799_992_800;

		$result = $this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$this->assertSame(1, $result->completedInHabitica);
		$this->assertSame(['up:d1'], $this->habitica->scores);
		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
	}

	public function testAHeldTickAlsoTickedInHabiticaScoresNothingMore(): void {
		$this->tickedBeforeTheReset();
		$this->habitica->daySettings['lastCron'] = 1_799_992_800;
		$this->habitica->dailies['d1']['completed'] = true;

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->scores);
		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
	}

	public function testATickOnYesterdaysOccurrenceBeforeTheResetScoresAtOnce(): void {
		$this->habitica->daySettings['lastCron'] = 1_799_992_800 - 86400;
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270114\r\nDUE;VALUE=DATE:20270114\r\nRRULE:FREQ=DAILY");
		$this->addDaily('d1', 'Stretch', ['frequency' => 'daily']);
		$this->runner()->run(self::UID);
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY");

		$this->runner()->run(self::UID);

		$this->assertSame(['up:d1'], $this->habitica->scores);
	}

	/**
	 * The task due today goes unticked, and the next morning Habitica's reset counts it as missed.
	 */
	private function missedYesterday(): void {
		$this->resetPassedYesterday(-1.5);
	}

	/**
	 * The task due today goes unticked, and the next morning Habitica's reset leaves the Daily's
	 * value at $value from 0.
	 */
	private function resetPassedYesterday(float $value): void {
		$this->linkedEveryDayDaily();
		$this->habitica->daySettings['lastCron'] = 1_799_992_800 + 86400;
		$this->habitica->dailies['d1']['history'] = [
			['date' => 1_799_992_800 * 1000, 'value' => 0, 'isDue' => true, 'completed' => true],
			['date' => (1_799_992_800 + 86400) * 1000, 'value' => $value, 'isDue' => true, 'completed' => false],
		];
		$this->runner(null, self::NOW + 86400)->run(self::UID);
	}

	public function testAMissedOccurrenceMovesTheTaskToTodays(): void {
		$this->missedYesterday();

		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
		$this->assertStringContainsString("DTSTART;VALUE=DATE:20270116\r\n", $this->mineObject());
		$this->assertSame(['missed: Stretch'], $this->activity());
		$this->assertSame([], $this->habitica->scores);
	}

	public function testAMissedOccurrenceMovesOnlyOnce(): void {
		$this->missedYesterday();

		$result = $this->runner(null, self::NOW + 86400)->run(self::UID);

		$this->assertSame(0, $result->updatedInNextcloud);
		$this->assertSame(['missed: Stretch'], $this->activity());
		$this->assertSame([], $this->habitica->scores);
	}

	public function testAMissedOccurrenceCanStayOpen(): void {
		Server::get(IConfig::class)->setUserValue(self::UID, 'habitica', 'move_missed', '0');
		$this->missedYesterday();
		$this->runner(null, self::NOW + 86400)->run(self::UID);

		$this->assertStringContainsString("DUE;VALUE=DATE:20270115\r\n", $this->mineObject());
		$this->assertSame(['missed: Stretch'], $this->activity());
		$this->assertSame([], $this->habitica->scores);
	}

	public function testMissedOccurrencesCanStayOutOfTheActivityFeed(): void {
		Server::get(IConfig::class)->setUserValue(self::UID, 'habitica', 'note_missed', '0');
		$this->missedYesterday();

		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
		$this->assertSame([], $this->activity());
	}

	public function testTickingAMissedOccurrenceLeftOpenScoresToday(): void {
		Server::get(IConfig::class)->setUserValue(self::UID, 'habitica', 'move_missed', '0');
		$this->missedYesterday();
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=DAILY");

		$this->runner(null, self::NOW + 86400)->run(self::UID);

		$this->assertSame(['up:d1'], $this->habitica->scores);
	}

	public function testAnOccurrenceHabiticaDidNotCountIsNotMissed(): void {
		// Asleep in the Inn, or the reset found the Daily not due: its value stays put.
		$this->resetPassedYesterday(0);

		$this->assertStringContainsString("DUE;VALUE=DATE:20270115\r\n", $this->mineObject());
		$this->assertSame([], $this->activity());
	}

	public function testAnOccurrenceNotYetPastTheResetIsNotMissed(): void {
		$this->linkedEveryDayDaily();
		// The next morning, before any Habitica app has run the reset.
		$this->runner(null, self::NOW + 86400)->run(self::UID);

		$this->assertStringContainsString("DUE;VALUE=DATE:20270115\r\n", $this->mineObject());
		$this->assertSame([], $this->activity());
	}
	/**
	 * @return array<string, mixed> The one Daily the app created
	 */
	private function createdDaily(): array {
		$created = array_values(array_filter($this->habitica->dailies, fn (array $daily): bool => str_starts_with((string)$daily['id'], 'daily-')));
		$this->assertCount(1, $created);
		return $created[0];
	}

	public function testARecurringTaskBecomesADailyDueOnTheSameDays(): void {
		$this->turnOnDailies();
		// Monday 2027-01-11
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDESCRIPTION:Knee exercises\r\nDTSTART;VALUE=DATE:20270111\r\nDUE;VALUE=DATE:20270111\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,TH");

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->createdInHabitica);
		$this->assertSame([], $this->habitica->todos);
		$daily = $this->createdDaily();
		$this->assertSame('Physio', $daily['text']);
		$this->assertSame('Knee exercises', $daily['notes']);
		$this->assertSame(TaskMapper::alias('mine'), $daily['alias']);
		$this->assertNotEmpty($daily['tags']);
		$schedule = DailySchedule::fromDaily($daily, -120);
		$this->assertNotNull($schedule);
		$this->assertSame(['2027-01-11', '2027-01-14', '2027-01-18', '2027-01-21'], array_values(array_filter(
			['2027-01-10', '2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14', '2027-01-15', '2027-01-16', '2027-01-17', '2027-01-18', '2027-01-19', '2027-01-20', '2027-01-21'],
			fn (string $day): bool => $schedule->isDueOn($day),
		)));
		$links = $this->links->findForUser(self::UID);
		$this->assertCount(1, $links);
		$this->assertTrue($links[0]->isDaily());
		$this->assertSame(['added_to_habitica: Physio'], $this->activity());
	}

	public function testANewDailyIsLeftAloneOnTheNextSync(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270118\r\nDUE;VALUE=DATE:20270118\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,TH");
		$this->runner()->run(self::UID);

		$result = $this->runner()->run(self::UID);

		$this->assertSame(0, $result->updatedInHabitica);
		$this->assertSame(0, $result->updatedInNextcloud);
		$this->assertSame([], $this->habitica->dailyUpdates);
	}

	public function testARecurringTaskIsNeverAToDoWhileDailiesSync(): void {
		$this->turnOnDailies();
		$this->habitica->failingTitles = ['Physio'];
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270118\r\nRRULE:FREQ=WEEKLY");

		$result = $this->runner()->run(self::UID);

		$this->assertCount(1, $result->errors);
		$this->assertSame([], $this->habitica->todos);
	}

	public function testARuleHabiticaCannotExpressKeepsItsRuleAndIsNotedOnce(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Pay rent\r\nDTSTART;VALUE=DATE:20270129\r\nDUE;VALUE=DATE:20270129\r\nRRULE:FREQ=MONTHLY;BYDAY=-1FR");

		$this->runner()->run(self::UID);
		$this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$daily = $this->createdDaily();
		$this->assertSame('monthly', $daily['frequency']);
		$this->assertSame([3], $daily['weeksOfMonth']);
		$this->assertStringContainsString("RRULE:FREQ=MONTHLY;BYDAY=-1FR\r\n", $this->mineObject());
		$this->assertSame([], $this->habitica->dailyUpdates);
		$this->assertSame(['added_to_habitica: Pay rent', 'approximated: Pay rent'], $this->activity());
	}

	public function testAScheduleEditedInHabiticaRewritesTheRule(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270118\r\nDUE;VALUE=DATE:20270118\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,TH");
		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];
		$this->habitica->dailies[$id]['repeat'] = ['m' => false, 't' => true, 'w' => false, 'th' => false, 'f' => true, 's' => false, 'su' => false];

		$this->runner()->run(self::UID);

		$ics = $this->mineObject();
		$this->assertStringContainsString('BYDAY=TU,FR', $ics);
		// The first Tuesday or Friday from the task's Monday.
		$this->assertStringContainsString("DUE;VALUE=DATE:20270119\r\n", $ics);
		$this->assertStringContainsString("DTSTART;VALUE=DATE:20270119\r\n", $ics);
		$this->assertSame([], $this->habitica->dailyUpdates);
		// Moving the task to the new schedule isn't a tick.
		$this->runner()->run(self::UID);
		$this->assertSame([], $this->habitica->scores);
	}

	public function testAnApproximateRuleGivesWayToAScheduleEditedInHabitica(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Pay rent\r\nDTSTART;VALUE=DATE:20270129\r\nDUE;VALUE=DATE:20270129\r\nRRULE:FREQ=MONTHLY;BYDAY=-1FR");
		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];
		$this->habitica->dailies[$id] = ['weeksOfMonth' => [], 'daysOfMonth' => [28]] + $this->habitica->dailies[$id];

		$this->runner()->run(self::UID);

		$this->assertStringContainsString("RRULE:FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=28\r\n", $this->mineObject());
		$this->assertStringContainsString("DUE;VALUE=DATE:20270228\r\n", $this->mineObject());
	}

	public function testARuleEditedInNextcloudUpdatesTheSchedule(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270118\r\nDUE;VALUE=DATE:20270118\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,TH");
		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270118\r\nDUE;VALUE=DATE:20270118\r\nRRULE:FREQ=DAILY;INTERVAL=2");

		$this->runner()->run(self::UID);

		$this->assertSame([$id], $this->habitica->dailyUpdates);
		$this->assertSame('daily', $this->habitica->dailies[$id]['frequency']);
		$this->assertSame(2, $this->habitica->dailies[$id]['everyX']);
		$this->assertStringContainsString("RRULE:FREQ=DAILY;INTERVAL=2\r\n", $this->mineObject());
	}

	public function testTitlesAndNotesSyncBothWaysForDailies(): void {
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['text'] = 'Stretch well';
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDESCRIPTION:Ten minutes\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY");

		$this->runner()->run(self::UID);

		$this->assertStringContainsString("SUMMARY:Stretch well\r\n", $this->mineObject());
		$this->assertSame('Ten minutes', $this->habitica->dailies['d1']['notes']);
		$this->assertSame([], $this->habitica->scores);
	}

	public function testALinkedDailysScheduleStandsWhenItsHistoryIsUnknown(): void {
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['everyX'] = 3;

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->dailyUpdates);
		$this->assertStringContainsString("RRULE:FREQ=DAILY;INTERVAL=3\r\n", $this->mineObject());
	}

	public function testATaskThatGainsARepeatRuleSwapsItsToDoForADaily(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Water plants\r\nDESCRIPTION:Balcony too\r\nPRIORITY:1\r\nDUE;VALUE=DATE:20270116");
		$this->runner()->run(self::UID);
		$todoId = $this->onlyTodoId();
		$this->habitica->todos[$todoId]['checklist'] = [['id' => 'i1', 'text' => 'Ferns', 'completed' => true]];
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Water plants\r\nDESCRIPTION:Balcony too\r\nPRIORITY:1\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=WEEKLY;BYDAY=SA");

		$this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->todos);
		$this->assertSame([$todoId], $this->habitica->deleted);
		$daily = $this->createdDaily();
		$this->assertSame('Water plants', $daily['text']);
		$this->assertSame('Balcony too', $daily['notes']);
		$this->assertSame(2.0, $daily['priority']);
		$this->assertSame([['text' => 'Ferns', 'completed' => true]], array_map(fn (array $item) => ['text' => $item['text'], 'completed' => $item['completed']], $daily['checklist']));
		$this->assertSame(TaskMapper::alias('mine'), $daily['alias'], 'the alias moves over once the To-Do is gone');
		$this->assertSame(['m' => false, 't' => false, 'w' => false, 'th' => false, 'f' => false, 's' => true, 'su' => false], $daily['repeat']);
		$links = array_values(array_filter($this->links->findForUser(self::UID), fn ($link) => !$link->isChecklistItem()));
		$this->assertCount(1, $links);
		$this->assertTrue($links[0]->isDaily());
		$this->assertSame(['added_to_habitica: Water plants', 'became_daily: Water plants'], $this->activity());
		$this->assertSame([], $this->habitica->scores);
	}

	public function testATaskThatLosesItsRepeatRuleSwapsItsDailyForAToDo(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270118\r\nDUE;VALUE=DATE:20270118\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,TH");
		$this->runner()->run(self::UID);
		$dailyId = (string)$this->createdDaily()['id'];
		$this->addTask($this->calendarId, 'sq', "SUMMARY:Squats\r\nRELATED-TO:mine");
		$this->runner()->run(self::UID);
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDUE;VALUE=DATE:20270118");

		$this->runner()->run(self::UID);
		$result = $this->runner()->run(self::UID);
		$this->assertSame([], $result->errors, 'the Subtask pairs again with the To-Do\'s checklist');

		$this->assertSame([$dailyId], $this->habitica->deletedDailies);
		$todo = $this->habitica->todos[$this->onlyTodoId()];
		$this->assertSame('Physio', $todo['text']);
		$this->assertSame([['text' => 'Squats', 'completed' => false]], array_map(fn (array $item) => ['text' => $item['text'], 'completed' => $item['completed']], $todo['checklist']));
		$this->assertCount(1, array_filter($this->links->findForUser(self::UID), fn ($link) => $link->isChecklistItem()));
		$this->assertNotNull($todo['date']);
		$links = array_values(array_filter($this->links->findForUser(self::UID), fn ($link) => !$link->isChecklistItem()));
		$this->assertCount(1, $links);
		$this->assertFalse($links[0]->isDaily());
		$this->assertSame(['added_to_habitica: Physio', 'became_todo: Physio'], $this->activity());
	}

	public function testACompletedToDoIsNeverSwapped(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Water plants\r\nDUE;VALUE=DATE:20270116");
		$this->runner()->run(self::UID);
		$todoId = $this->onlyTodoId();
		$this->habitica->completed[$todoId] = ['completed' => true] + $this->habitica->todos[$todoId];
		unset($this->habitica->todos[$todoId]);
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Water plants\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=WEEKLY");

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->deleted);
		$this->assertSame([], array_filter($this->habitica->dailies, fn (array $daily): bool => str_starts_with((string)$daily['id'], 'daily-')));
	}

	public function testAFailedSwapKeepsTheOldCounterpart(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Water plants\r\nDUE;VALUE=DATE:20270116");
		$this->runner()->run(self::UID);
		$todoId = $this->onlyTodoId();
		$this->habitica->failingTitles = ['Water plants'];
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Water plants\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=WEEKLY");

		$result = $this->runner()->run(self::UID);

		$this->assertCount(1, $result->errors);
		$this->assertSame([], $this->habitica->deleted);
		$this->assertArrayHasKey($todoId, $this->habitica->todos);
		$this->assertSame($todoId, $this->links->findForUser(self::UID)[0]->getHabiticaId());
	}

	public function testWithoutDailiesARepeatingTaskKeepsItsToDo(): void {
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Water plants\r\nDUE;VALUE=DATE:20270116");
		$this->runner()->run(self::UID);
		$todoId = $this->onlyTodoId();
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Water plants\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=WEEKLY");

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->deleted);
		$this->assertArrayHasKey($todoId, $this->habitica->todos);
	}

	private const NO_DAYS = ['m' => false, 't' => false, 'w' => false, 'th' => false, 'f' => false, 's' => false, 'su' => false];

	public function testTickingTheLastOccurrenceInHabiticaEndsTheSeries(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY;UNTIL=20270115");
		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];
		$this->habitica->dailies[$id]['completed'] = true;

		$this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$this->assertStringContainsString("STATUS:COMPLETED\r\n", $this->mineObject());
		$this->assertSame(self::NO_DAYS, $this->habitica->dailies[$id]['repeat']);
		$this->assertSame('weekly', $this->habitica->dailies[$id]['frequency']);
		$this->assertSame([], $this->habitica->deletedDailies);
		$this->assertCount(1, $this->links->findForUser(self::UID));
		$this->assertSame(['added_to_habitica: Physio', 'approximated: Physio', 'completed_from_habitica: Physio', 'series_ended: Physio'], $this->activity());
		$this->assertSame([], $this->habitica->scores);
	}

	public function testCompletingTheWholeSeriesInNextcloudEndsIt(): void {
		$this->linkedEveryDayDaily();
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY\r\nSTATUS:COMPLETED\r\nCOMPLETED:20270115T080000Z");

		$this->runner()->run(self::UID);

		$this->assertSame(['up:d1'], $this->habitica->scores);
		$this->assertSame(self::NO_DAYS, $this->habitica->dailies['d1']['repeat']);
	}

	public function testMovingTheEndLaterMakesTheDailyDueAgain(): void {
		$this->linkedEveryDayDaily();
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY;UNTIL=20270110");
		$this->runner()->run(self::UID);
		$this->assertSame(self::NO_DAYS, $this->habitica->dailies['d1']['repeat']);

		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY;UNTIL=20270301");
		$this->runner()->run(self::UID);

		$this->assertSame('daily', $this->habitica->dailies['d1']['frequency']);
		$schedule = DailySchedule::fromDaily($this->habitica->dailies['d1'], -120);
		$this->assertNotNull($schedule);
		$this->assertTrue($schedule->isDueOn('2027-01-16'));
		$this->assertSame(['series_ended: Stretch', 'approximated: Stretch'], $this->activity());
	}

	/**
	 * @return list<string> The Daily's checklist, each item marked done or not
	 */
	private function dailyChecklist(string $dailyId): array {
		return array_map(fn (array $item): string => ($item['completed'] ? '[x] ' : '[ ] ') . $item['text'], $this->habitica->dailies[$dailyId]['checklist'] ?? []);
	}

	/**
	 * Stretch, linked as in {@see linkedEveryDayDaily()}, with a "Warm up" Subtask on its checklist.
	 */
	private function dailyWithSubtask(): void {
		$this->linkedEveryDayDaily();
		$this->addTask($this->calendarId, 'warm', "SUMMARY:Warm up\r\nRELATED-TO:mine");
		$this->runner()->run(self::UID);
		$this->assertSame(['[ ] Warm up'], $this->dailyChecklist('d1'));
	}

	private function itemOf(string $dailyId, string $text): string {
		foreach ($this->habitica->dailies[$dailyId]['checklist'] ?? [] as $item) {
			if ($item['text'] === $text) {
				return $item['id'];
			}
		}
		$this->fail("No item $text");
	}

	public function testDailyChecklistsTickBothWays(): void {
		$this->dailyWithSubtask();

		$this->editTask($this->calendarId, 'warm', "SUMMARY:Warm up\r\nRELATED-TO:mine\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);
		$this->assertSame(['[x] Warm up'], $this->dailyChecklist('d1'));

		$this->habitica->toggleChecklistItem(new Credentials('habitica-id', 'secret'), 'd1', $this->itemOf('d1', 'Warm up'));
		$this->habitica->dailies['d1']['updatedAt'] = '2099-01-01T00:00:00.000Z';
		$this->runner()->run(self::UID);
		$this->assertTrue($this->task('warm')->isOpen());
	}

	public function testANewDailyTakesItsTasksSubtasks(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270118\r\nDUE;VALUE=DATE:20270118\r\nRRULE:FREQ=WEEKLY");
		$this->addTask($this->calendarId, 'sq', "SUMMARY:Squats\r\nRELATED-TO:mine");

		$this->runner()->run(self::UID);

		$this->assertSame(['[ ] Squats'], $this->dailyChecklist((string)$this->createdDaily()['id']));
	}

	public function testTicksStartFreshWhenTheTaskMovesOn(): void {
		$this->dailyWithSubtask();
		$this->editTask($this->calendarId, 'warm', "SUMMARY:Warm up\r\nRELATED-TO:mine\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);
		$this->habitica->checklistCalls = [];
		$this->habitica->dailies['d1']['completed'] = true;

		$this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$this->assertStringContainsString("DUE;VALUE=DATE:20270116\r\n", $this->mineObject());
		$this->assertTrue($this->task('warm')->isOpen());
		// Habitica keeps today's ticks until its reset.
		$this->assertSame(['[x] Warm up'], $this->dailyChecklist('d1'));
		$this->assertSame([], $this->habitica->checklistCalls);

		// Habitica's reset clears the checklist, which nothing needs to echo.
		$this->habitica->daySettings['lastCron'] = 1_799_992_800 + 86400;
		$this->habitica->dailies['d1']['completed'] = false;
		$this->habitica->dailies['d1']['checklist'][0]['completed'] = false;
		$result = $this->runner(null, self::NOW + 86400)->run(self::UID);

		$this->assertSame([], $this->habitica->checklistCalls);
		$this->assertSame(0, $result->updatedInNextcloud);
		$this->assertTrue($this->task('warm')->isOpen());
	}

	public function testTickingTheTaskInNextcloudStartsItsSubtasksFresh(): void {
		$this->dailyWithSubtask();
		$this->editTask($this->calendarId, 'warm', "SUMMARY:Warm up\r\nRELATED-TO:mine\r\nSTATUS:COMPLETED");
		$this->runner()->run(self::UID);
		$this->editTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270116\r\nDUE;VALUE=DATE:20270116\r\nRRULE:FREQ=DAILY");

		$this->runner()->run(self::UID);

		$this->assertSame(['up:d1'], $this->habitica->scores);
		$this->assertTrue($this->task('warm')->isOpen());
	}

	public function testDeeperSubtasksOfADailyGoInItsNotes(): void {
		$this->linkedEveryDayDaily();
		$this->addTask($this->calendarId, 'warm', "SUMMARY:Warm up\r\nRELATED-TO:mine");
		$this->addTask($this->calendarId, 'neck', "SUMMARY:Neck\r\nRELATED-TO:warm");

		$this->runner()->run(self::UID);

		$this->assertSame(['[ ] Warm up'], $this->dailyChecklist('d1'));
		$this->assertSame("---\n- [ ] Warm up\n  - [ ] Neck", $this->habitica->dailies['d1']['notes']);
	}

	/** Physio, due at 08:00 local time from Monday 2027-01-18, with an alarm a quarter of an hour before */
	private const TIMED_PHYSIO = "SUMMARY:Physio\r\nDTSTART;TZID=Asia/Jerusalem:20270118T080000\r\nDUE;TZID=Asia/Jerusalem:20270118T080000\r\nRRULE:FREQ=WEEKLY;BYDAY=MO\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;RELATED=END:-PT15M\r\nEND:VALARM";

	/**
	 * @return list<string> The Daily's reminder times of day, local time
	 */
	private function reminderTimes(string $dailyId): array {
		return array_values(TaskMapper::dailyReminderTimes($this->habitica->dailies[$dailyId], new \DateTimeZone('Asia/Jerusalem')));
	}

	public function testAlarmsOfATimedTaskBecomeDailyReminders(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', self::TIMED_PHYSIO);

		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];
		$result = $this->runner()->run(self::UID);

		$this->assertSame(['07:45'], $this->reminderTimes($id));
		$this->assertSame(0, $result->updatedInHabitica);
		$this->assertSame(0, $result->updatedInNextcloud);
	}

	public function testChangingTheDueTimeMovesTheReminder(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', self::TIMED_PHYSIO);
		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];

		$this->editTask($this->calendarId, 'mine', str_replace('T080000', 'T093000', self::TIMED_PHYSIO));
		$this->runner()->run(self::UID);

		$this->assertSame(['09:15'], $this->reminderTimes($id));
	}

	public function testAReminderTimeSetInHabiticaBecomesAnAlarm(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', self::TIMED_PHYSIO);
		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];
		$this->habitica->dailies[$id]['reminders'] = [['id' => 'r1', 'time' => '2027-01-15T04:30:00.000Z']];

		$this->runner()->run(self::UID);

		$this->assertStringContainsString("TRIGGER;RELATED=END:-PT1H30M\r\n", $this->mineObject());
		$this->assertStringNotContainsString('-PT0H15M', $this->mineObject());
		$this->assertStringNotContainsString('-PT15M', $this->mineObject());
		$this->assertSame([], $this->habitica->dailyUpdates);
	}

	public function testATaskDueOnADateAloneKeepsItsAlarms(): void {
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;VALUE=DATE:20270118\r\nDUE;VALUE=DATE:20270118\r\nRRULE:FREQ=WEEKLY\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER;VALUE=DATE-TIME:20270118T070000Z\r\nEND:VALARM");
		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];
		$this->habitica->dailies[$id]['reminders'] = [['id' => 'r1', 'time' => '2027-01-15T04:30:00.000Z']];

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->dailyUpdates);
		$this->assertStringContainsString("TRIGGER;VALUE=DATE-TIME:20270118T070000Z\r\n", $this->mineObject());
		$this->assertStringNotContainsString('RELATED=END', $this->mineObject());
	}

	public function testTheDueTimeReminderAppliesToDailiesAndNeverComesBack(): void {
		Server::get(IConfig::class)->setUserValue(self::UID, 'habitica', 'due_time_reminder', '1');
		$this->turnOnDailies();
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Physio\r\nDTSTART;TZID=Asia/Jerusalem:20270118T080000\r\nDUE;TZID=Asia/Jerusalem:20270118T080000\r\nRRULE:FREQ=WEEKLY");

		$this->runner()->run(self::UID);
		$id = (string)$this->createdDaily()['id'];
		$this->runner()->run(self::UID);

		$this->assertSame(['08:00'], $this->reminderTimes($id));
		$this->assertStringNotContainsString('VALARM', $this->mineObject());
		$this->assertSame([], $this->habitica->dailyUpdates);
	}

	public function testDeletingARecurringTaskDeletesItsDaily(): void {
		$this->linkedEveryDayDaily();
		$this->deleteTask($this->calendarId, 'mine');

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->deletedInHabitica);
		$this->assertSame(['d1'], $this->habitica->deletedDailies);
		$this->assertSame([], $this->links->findForUser(self::UID));
		$this->assertSame(['removed_from_habitica: Stretch'], $this->activity());
	}

	public function testDeletingADailyTrashesItsTask(): void {
		$this->linkedEveryDayDaily();
		unset($this->habitica->dailies['d1']);

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->deletedInNextcloud);
		$this->assertSame([], $this->taskTitles($this->calendarId));
		$this->assertSame([], $this->links->findForUser(self::UID));
		$this->assertSame(['trashed: Stretch'], $this->activity());
	}

	public function testADailyHabiticaLeavesOutOfItsListIsNotTakenForDeleted(): void {
		$this->linkedEveryDayDaily();
		$this->habitica->unlistedDailies = ['d1'];

		$this->runner()->run(self::UID);

		$this->assertSame(['Stretch'], $this->taskTitles($this->calendarId));
		$this->assertCount(1, $this->links->findForUser(self::UID));
	}

	public function testRetaggingADailyMovesItsTask(): void {
		$work = $this->syncSecondList();
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['tags'] = ['work-tag'];

		$result = $this->runner()->run(self::UID);

		$this->assertSame(1, $result->moved);
		$this->assertSame([], $this->taskTitles($this->calendarId));
		$this->assertSame(['Stretch'], $this->taskTitles($work));
		$this->assertSame($work, $this->links->findForUser(self::UID)[0]->getCalendarId());
		$this->assertSame([], $this->habitica->deletedDailies);
		$this->assertSame(0, $this->runner()->run(self::UID)->moved, 'nothing moves once it is in place');
	}

	public function testMovingARecurringTaskToAnotherListRetagsItsDaily(): void {
		$work = $this->syncSecondList();
		$this->linkedEveryDayDaily();
		$this->habitica->dailies['d1']['tags'] = ['list-tag', 'own-tag'];
		$ics = $this->mineObject();
		$this->deleteTask($this->calendarId, 'mine');
		$this->backend->createCalendarObject($work, 'mine.ics', $ics);

		$result = $this->runner()->run(self::UID);
		$this->runner()->run(self::UID);

		$this->assertSame(1, $result->moved);
		$this->assertSame(['own-tag', 'work-tag'], $this->habitica->dailies['d1']['tags']);
		$this->assertSame([], $this->habitica->deletedDailies);
		$this->assertSame([], $this->habitica->todos);
		$link = $this->links->findForUser(self::UID)[0];
		$this->assertSame($work, $link->getCalendarId());
		$this->assertTrue($link->isDaily());
	}

	public function testAListThatStoppedSyncingKeepsItsDailies(): void {
		$this->linkedEveryDayDaily();
		foreach ($this->syncedLists->findForUser(self::UID) as $list) {
			$this->syncedLists->delete($list);
		}
		$this->deleteTask($this->calendarId, 'mine');

		$this->runner()->run(self::UID);

		$this->assertSame([], $this->habitica->deletedDailies);
	}

	public function testResettingLinksPairsEverythingAgainAfterTheReview(): void {
		$this->turnOnDailies();
		// A task the app gave a To-Do, a To-Do the app gave a task, and a Daily linked by title.
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->habitica->todos['h1'] = ['id' => 'h1', 'text' => 'Water plants', 'tags' => []];
		$this->addTask($this->calendarId, 'mine', "SUMMARY:Stretch\r\nDTSTART;VALUE=DATE:20270115\r\nDUE;VALUE=DATE:20270115\r\nRRULE:FREQ=DAILY");
		$this->addDaily('d1', 'Stretch', ['frequency' => 'daily', 'priority' => 0.1]);
		$this->runner()->run(self::UID);
		$before = count($this->links->findForUser(self::UID));

		$removed = $this->runner()->resetLinks(self::UID);

		$this->assertSame($before, $removed);
		$this->assertSame([], $this->links->findForUser(self::UID));
		foreach ($this->syncedLists->findForUser(self::UID) as $list) {
			$this->assertNull($list->getFirstSyncedAt());
		}

		// Nothing syncs until the review is confirmed.
		$waiting = $this->runner()->run(self::UID);
		$this->assertSame(0, $waiting->createdInHabitica + $waiting->createdInNextcloud + $waiting->linked);
		$this->assertSame([], $this->links->findForUser(self::UID));

		$this->runner()->run(self::UID, true);
		$this->runner()->run(self::UID);

		$this->assertSame(['Buy milk', 'Stretch', 'Water plants'], $this->taskTitles($this->calendarId));
		$this->assertSame(['Buy milk', 'Water plants'], $this->todoTitles());
		$this->assertSame(['d1'], array_keys($this->habitica->dailies));
		$this->assertCount($before, $this->links->findForUser(self::UID));
		$this->assertSame([], $this->habitica->deleted);
		$this->assertSame([], $this->habitica->deletedDailies);
	}

	public function testLinksAreNotResetWhileASyncRuns(): void {
		$this->addTask($this->calendarId, 'a', 'SUMMARY:Buy milk');
		$this->runner()->run(self::UID);
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willThrowException(new LockedException('habitica/sync/' . self::UID));

		$this->assertNull($this->runner($locking)->resetLinks(self::UID));
		$this->assertCount(1, $this->links->findForUser(self::UID));
	}
}
