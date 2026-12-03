<?php

declare(strict_types=1);

namespace OCA\Habitica\Tests\E2E;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Habitica\Db\ActivityMapper;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Db\SyncedList;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Service\CreatedTags;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Sync\SyncRunner;
use OCA\Habitica\Sync\TaskMapper;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Tasks\TaskListStore;
use OCA\Habitica\Util\Json;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;

require_once __DIR__ . '/Ledger.php';

/**
 * Sync against a real Habitica account, run by hand with `make test-e2e`.
 *
 * The account is shared with real use, so the run is add-only: a throwaway Nextcloud account syncs
 * one task list whose List Tag the run creates, and that list is not the Default List, so only
 * To-Dos carrying the run's tag ever reach it. Everything created in Habitica goes into the
 * {@see Ledger} first and is removed at the end, or at the start of the next run.
 */
class RealAccountTest extends TestCase {
	private const UID = 'habitica-e2e-runner';

	private static HabiticaClient $habitica;
	private static Credentials $credentials;
	private static Ledger $ledger;

	private CalDavBackend $backend;
	private LinkMapper $links;
	private int $calendarId;
	private string $listTagId;

	public static function setUpBeforeClass(): void {
		$userId = getenv('HABITICA_USER_ID');
		$token = getenv('HABITICA_API_TOKEN');
		// Runners that name the tests directory on the command line bypass the config's exclusion.
		if (!is_string($userId) || $userId === '' || !is_string($token) || $token === '') {
			self::markTestSkipped('HABITICA_USER_ID and HABITICA_API_TOKEN must both be set; run it with `make test-e2e`.');
		}
		self::$credentials = new Credentials($userId, $token);
		self::$habitica = Server::get(HabiticaClient::class);
		self::$ledger = new Ledger(__DIR__ . '/.ledger.json');
		self::assertSame([], self::$ledger->cleanUp(self::$habitica, self::$credentials), 'leftovers of an earlier run');
	}

	protected function setUp(): void {
		self::removeUser();
		Server::get(IUserManager::class)->createUser(self::UID, 'habitica-e2e-' . bin2hex(random_bytes(8)));
		$this->backend = Server::get(CalDavBackend::class);
		$this->links = Server::get(LinkMapper::class);

		$this->listTagId = self::$habitica->createTag(self::$credentials, Ledger::PREFIX . ' ' . date('Y-m-d H:i:s'));
		self::$ledger->addTag($this->listTagId);

		$this->calendarId = $this->backend->createCalendar('principals/users/' . self::UID, 'e2e', [
			'{DAV:}displayname' => 'E2E',
			'{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VTODO']),
		]);
		Server::get(CredentialStore::class)->save(self::UID, self::$credentials, 'e2e');

		$list = new SyncedList();
		$list->setUserId(self::UID);
		$list->setCalendarId($this->calendarId);
		$list->setListTagId($this->listTagId);
		$list->setListTagName(Ledger::PREFIX);
		$list->setIsDefault(false);
		$list->setCreatedAt(time());
		$list->setFirstSyncedAt(time());
		Server::get(SyncedListMapper::class)->insert($list);
	}

	protected function tearDown(): void {
		$this->record();
		self::removeUser();
	}

	public static function tearDownAfterClass(): void {
		if (!isset(self::$ledger)) {
			return;
		}
		$problems = self::$ledger->cleanUp(self::$habitica, self::$credentials);
		self::assertSame([], $problems, 'cleanup');
	}

	public function testSyncBothWays(): void {
		// Nextcloud → Habitica, with a Subtask and a Category.
		$this->put('nc', 'SUMMARY:' . Ledger::PREFIX . " from Nextcloud\r\nCATEGORIES:" . Ledger::PREFIX . ' category');
		$this->put('nc-sub', 'SUMMARY:' . Ledger::PREFIX . " step\r\nRELATED-TO:nc");
		$this->sync();
		$fromNextcloud = $this->todoFor('nc');
		$this->assertContains($this->listTagId, TaskMapper::todoTags($fromNextcloud));
		$this->assertCount(2, TaskMapper::todoTags($fromNextcloud), 'List Tag and Category');
		$this->assertSame([Ledger::PREFIX . ' step'], array_column(Json::asArray($fromNextcloud['checklist'] ?? null), 'text'));

		// Habitica → Nextcloud: only To-Dos with this run's tag come in.
		$created = self::$habitica->createTodo(self::$credentials, ['type' => 'todo', 'text' => Ledger::PREFIX . ' from Habitica', 'tags' => [$this->listTagId]]);
		$fromHabiticaId = Json::stringAt($created, 'id') ?? '';
		self::$ledger->addTodo($fromHabiticaId);
		$this->sync();
		$fromHabitica = $this->taskTitled(Ledger::PREFIX . ' from Habitica');
		$this->assertNotNull($fromHabitica);
		$this->assertCount(2, $this->tasks(), 'nothing else was imported');

		// Edits both ways.
		$this->put('nc', 'SUMMARY:' . Ledger::PREFIX . " from Nextcloud, renamed\r\nCATEGORIES:" . Ledger::PREFIX . ' category', false);
		self::$habitica->updateTodo(self::$credentials, $fromHabiticaId, ['notes' => 'Written in Habitica']);
		$this->sync();
		$this->assertSame(Ledger::PREFIX . ' from Nextcloud, renamed', Json::stringAt($this->todoFor('nc'), 'text'));
		$this->assertSame('Written in Habitica', $this->taskTitled(Ledger::PREFIX . ' from Habitica')?->fields->notes);

		// Completing both ways; completing in Nextcloud scores the To-Do.
		$this->put('nc', 'SUMMARY:' . Ledger::PREFIX . " from Nextcloud, renamed\r\nCATEGORIES:" . Ledger::PREFIX . " category\r\nSTATUS:COMPLETED", false);
		self::$habitica->scoreTodo(self::$credentials, $fromHabiticaId, true);
		$this->sync();
		$this->assertTrue(($this->todoFor('nc')['completed'] ?? null) === true);
		$this->assertTrue($this->taskTitled(Ledger::PREFIX . ' from Habitica')?->fields->completed);

		// Deleting an open item, both ways.
		$this->put('gone', 'SUMMARY:' . Ledger::PREFIX . ' deleted in Nextcloud');
		$this->sync();
		$goneId = Json::stringAt($this->todoFor('gone'), 'id') ?? '';
		$this->backend->deleteCalendarObject($this->calendarId, 'gone.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
		$this->sync();
		$this->assertNull(self::$habitica->getTodo(self::$credentials, $goneId));

		$doomed = self::$habitica->createTodo(self::$credentials, ['type' => 'todo', 'text' => Ledger::PREFIX . ' deleted in Habitica', 'tags' => [$this->listTagId]]);
		$doomedId = Json::stringAt($doomed, 'id') ?? '';
		self::$ledger->addTodo($doomedId);
		$this->sync();
		$this->assertNotNull($this->taskTitled(Ledger::PREFIX . ' deleted in Habitica'));
		self::$habitica->deleteTodo(self::$credentials, $doomedId);
		$this->sync();
		$this->assertNull($this->taskTitled(Ledger::PREFIX . ' deleted in Habitica'));
	}

	private function sync(): void {
		$result = Server::get(SyncRunner::class)->run(self::UID);
		$this->record();
		$this->assertSame([], $result->errors);
	}

	/**
	 * Put every To-Do and tag sync made for the test account into the ledger.
	 */
	private function record(): void {
		foreach ($this->links->findForUser(self::UID) as $link) {
			if (!$link->isChecklistItem()) {
				self::$ledger->addTodo($link->getHabiticaId());
			}
		}
		foreach (Server::get(CreatedTags::class)->all(self::UID) as $tagId) {
			self::$ledger->addTag($tagId);
		}
	}

	private function put(string $uid, string $properties, bool $create = true): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//habitica-e2e//EN\r\nBEGIN:VTODO\r\nUID:$uid\r\n"
			. 'DTSTAMP:' . gmdate('Ymd\THis\Z') . "\r\n$properties\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
		if ($create) {
			$this->backend->createCalendarObject($this->calendarId, "$uid.ics", $ics);
		} else {
			$this->backend->updateCalendarObject($this->calendarId, "$uid.ics", $ics);
		}
		// Writing a task pushes it to Habitica right away.
		$this->record();
	}

	/**
	 * @return array<array-key, mixed>
	 */
	private function todoFor(string $uid): array {
		$link = $this->links->findForTask(self::UID, $this->calendarId, "$uid.ics");
		$this->assertNotNull($link, "task $uid is linked");
		$todo = self::$habitica->getTodo(self::$credentials, $link->getHabiticaId());
		$this->assertNotNull($todo, "To-Do of task $uid exists");
		return $todo;
	}

	/**
	 * @return list<NextcloudTask>
	 */
	private function tasks(): array {
		return array_values(array_filter(Server::get(TaskListStore::class)->tasks($this->calendarId), fn (NextcloudTask $task) => !$task->isSubtask()));
	}

	private function taskTitled(string $title): ?NextcloudTask {
		foreach ($this->tasks() as $task) {
			if ($task->fields->title === $title) {
				return $task;
			}
		}
		return null;
	}

	private static function removeUser(): void {
		Server::get(SyncedListMapper::class)->deleteForUser(self::UID);
		Server::get(LinkMapper::class)->deleteForUser(self::UID);
		Server::get(ActivityMapper::class)->deleteForUser(self::UID);
		$user = Server::get(IUserManager::class)->get(self::UID);
		if ($user === null) {
			return;
		}
		$backend = Server::get(CalDavBackend::class);
		foreach ($backend->getCalendarsForUser('principals/users/' . self::UID) as $calendar) {
			$backend->deleteCalendar($calendar['id'], true);
		}
		$user->delete();
	}
}
