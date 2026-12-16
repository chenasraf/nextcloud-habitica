<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\Activity;
use OCA\Habitica\Db\Link;
use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Habitica\Credentials;
use OCA\Habitica\Habitica\HabiticaClient;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\Service\ActivityLog;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Tasks\NextcloudTask;
use OCA\Habitica\Tasks\TaskListStore;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * The Dailies part of a sync pass: links Dailies to same-titled Recurring Tasks, gives every other
 * Daily a Recurring Task of its own and every other Recurring Task a Daily, and keeps each pair in
 * step, field by field and as either side is ticked off.
 */
class DailySync {
	/** The fields a Daily shares with its task, besides its Schedule */
	private const FIELDS = [TaskFields::TITLE, TaskFields::NOTES, TaskFields::DIFFICULTY, TaskFields::CATEGORIES, TaskFields::OUTLINE];
	/** The Schedule's fingerprint in a Link's Baseline */
	private const SCHEDULE = 'schedule';
	/** The reminder times of day in a Link's Baseline */
	private const REMINDERS = 'times';
	/** The Baseline's Schedule once the task's series has ended and its Daily is due on no days */
	private const ENDED = 'ended';
	/** A Schedule due on no days, so Habitica stops expecting the Daily without it being deleted */
	private const NO_DAYS = ['frequency' => 'weekly', 'repeat' => ['m' => false, 't' => false, 'w' => false, 'th' => false, 'f' => false, 's' => false, 'su' => false]];

	public function __construct(
		private PairSync $pairs,
		private ChecklistSync $checklist,
		private LinkMapper $links,
		private TaskListStore $taskLists,
		private UserPreferences $preferences,
		private ActivityLog $activity,
		private ITimeFactory $timeFactory,
		private ISecureRandom $random,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * What {@see pass()} would do now.
	 *
	 * @param list<NextcloudTask> $tasks Every task in the active Synced Lists
	 * @throws HabiticaException
	 */
	public function plan(HabiticaClient $habitica, Credentials $credentials, SyncState $state, array $tasks): DailyPlan {
		$settings = $habitica->getDaySettings($credentials);
		return $this->load($settings, $this->dailies($habitica, $credentials), $state, $tasks, null)['plan'];
	}

	/**
	 * @param list<NextcloudTask> $tasks Every task in the active Synced Lists
	 * @param array<int, Subtasks> $subtasks By task list
	 * @throws HabiticaException
	 */
	public function pass(string $uid, HabiticaClient $habitica, Credentials $credentials, SyncState $state, array $tasks, array $subtasks, SyncResult $result): void {
		$settings = $habitica->getDaySettings($credentials);
		$dailies = $this->dailies($habitica, $credentials);
		$tz = $this->preferences->timezone($uid);
		$now = \DateTimeImmutable::createFromFormat('U', (string)$this->timeFactory->getTime()) ?: new \DateTimeImmutable();
		$trashed = $this->follow($uid, $habitica, $credentials, $state, $tasks, $dailies, $result);
		// A task trashed with its Daily must not come back as a new one.
		$tasks = array_values(array_filter($tasks, fn (NextcloudTask $task): bool => !in_array($task->calendarId . '/' . $task->objectUri, $trashed, true)));
		$replacements = DailyPlanner::replacements($state->existingLinks(), $state->dailyLinks(), $tasks, $state->todos);
		$this->replace($uid, $habitica, $credentials, $state, $replacements, $dailies, $settings['timezoneOffset'], $tz, $now, $result);
		['plan' => $plan, 'today' => $today, 'tickDay' => $tickDay, 'offset' => $offset] = $this->load($settings, $dailies, $state, $tasks, $state->todos);

		$byKey = [];
		foreach ($tasks as $task) {
			$byKey[$task->calendarId . '/' . $task->objectUri] = $task;
		}
		foreach ($state->dailyLinks() as $dailyId => $link) {
			$task = $byKey[$link->getCalendarId() . '/' . $link->getObjectUri()] ?? null;
			$daily = $dailies[$dailyId] ?? null;
			if ($task === null || $daily === null) {
				continue;
			}
			try {
				$forward = $this->completion($uid, $habitica, $credentials, $link, $task, $daily, $today, $tickDay, $offset, $settings['dayStart'], $tz, $now, $result);
				$this->merge($uid, $habitica, $credentials, $link, $task, $daily, $offset, $today, $tz, $now, $result);
				$list = $subtasks[$task->calendarId] ?? null;
				if ($forward) {
					// A new occurrence starts with a fresh checklist, as Habitica's reset gives the Daily.
					$this->untick($list?->children($task->uid) ?? [], $now, $result);
				} elseif ($list !== null) {
					$progress = $link->dailyState();
					$doneToday = $progress['day'] === $tickDay || $progress['held'] !== null;
					$this->checklist->sync($habitica, $credentials, $link, $list->children($task->uid), $state->itemLinks($dailyId), $daily, $result, !$doneToday);
				}
			} catch (InvalidCredentialsException $e) {
				throw $e;
			} catch (\Exception $e) {
				$this->logger->warning('Could not bring a recurring task in step with its Daily', ['uid' => $uid, 'exception' => $e]);
				$result->fail($task->fields->title . ': ' . $e->getMessage());
			}
		}

		foreach ($plan->matches as $match) {
			$task = $match['task'];
			$link = $this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, $match['dailyId'], $task->fields, null, Link::TYPE_DAILY);
			$this->remember($link, $this->taskLists->taskData($task->calendarId, $task->objectUri), $tz);
			$state->addDailyLink($link);
			$result->linked++;
		}

		$difficulty = $this->preferences->difficultyMap($uid);
		foreach ($plan->toNextcloud as ['daily' => $daily, 'schedule' => $schedule, 'list' => $list]) {
			// A Daily already done next comes due after the day it was done for.
			$from = ($daily['completed'] ?? false) === true ? max($today, HabiticaDay::next($tickDay)) : $today;
			$day = $schedule->dueOnOrAfter($from);
			$dailyId = Json::stringAt($daily, 'id');
			if ($day === null || $dailyId === null) {
				continue;
			}

			$read = $this->pairs->todoFields($uid, $daily);
			// Daily reminders are times of day, not moments; they sync separately.
			$fields = new TaskFields($read->title, $read->notes, false, $day, [], $read->difficulty, $read->categories);
			$taskUid = $this->random->generate(32, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
			$objectUri = $taskUid . '.ics';
			$ics = TaskMapper::newRecurringVTodo($fields, $taskUid, $now, $schedule->repeatRule(), $day, $tz, $difficulty);
			try {
				$this->taskLists->createTask($list->getCalendarId(), $objectUri, $ics);
			} catch (\Exception $e) {
				$this->logger->warning('Could not create a recurring task for a Habitica Daily', ['uid' => $uid, 'exception' => $e]);
				$result->fail($fields->title . ': ' . $e->getMessage());
				continue;
			}
			$link = $this->pairs->link($uid, $list->getCalendarId(), $objectUri, $taskUid, $dailyId, $fields, null, Link::TYPE_DAILY);
			$link->setBaselineHashes([self::SCHEDULE => $schedule->fingerprint()] + $link->baselineHashes());
			$this->remember($link, $ics, $tz);
			$state->addDailyLink($link);
			$result->createdInNextcloud++;
			$this->activity->record($uid, Activity::ADDED_FROM_HABITICA, $fields->title);
		}

		$listTags = [];
		foreach ($state->lists as $list) {
			$listTags[$list->getCalendarId()] = $list->getListTagId();
		}
		foreach ($plan->toHabitica as ['task' => $task, 'schedule' => $schedule, 'approximate' => $approximate]) {
			$listTagId = $listTags[$task->calendarId] ?? null;
			if ($listTagId === null) {
				continue;
			}
			$reminders = $this->newReminders($uid, $task, $tz, $now);
			try {
				$created = $habitica->createDaily($credentials, $this->pairs->newDaily($uid, $task, $listTagId) + $schedule->toDaily($offset) + ['reminders' => $reminders['reminders']]);
			} catch (InvalidCredentialsException $e) {
				throw $e;
			} catch (HabiticaException $e) {
				$this->logger->warning('Could not create a Habitica Daily for a recurring task', ['uid' => $uid, 'exception' => $e]);
				$result->fail($task->fields->title . ': ' . $e->getMessage());
				continue;
			}
			$link = $this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, Json::stringAt($created, 'id') ?? '', $task->fields, $reminders['appReminder'], Link::TYPE_DAILY);
			$link->setBaselineHashes(self::dailyBaseline($schedule, $reminders['times']) + $link->baselineHashes());
			$this->remember($link, $this->taskLists->taskData($task->calendarId, $task->objectUri), $tz);
			$state->addDailyLink($link);
			$result->createdInHabitica++;
			$this->activity->record($uid, Activity::ADDED_TO_HABITICA, $task->fields->title);
			$list = $subtasks[$task->calendarId] ?? null;
			if ($list !== null) {
				$this->checklist->sync($habitica, $credentials, $link, $list->children($task->uid), [], $created, $result);
			}
			if ($approximate) {
				$this->noteApproximate($uid, $link, $task->fields->title);
			}
		}
	}

	/**
	 * Keep each pair together as either side moves or goes. A Daily retagged with another Synced
	 * List's List Tag moves its task there, and a task moved to another Synced List swaps its Daily's
	 * List Tag (ADR 0002). Deleting either side deletes the other: a Daily is never done for good,
	 * so ADR 0004's rule for open items always applies.
	 *
	 * @param list<NextcloudTask> $tasks Every task in the active Synced Lists
	 * @param array<string, array<array-key, mixed>> $dailies Every Daily by Habitica ID, kept up to date
	 * @return list<string> The tasks trashed, as "calendarId/objectUri"
	 * @throws HabiticaException
	 */
	private function follow(string $uid, HabiticaClient $habitica, Credentials $credentials, SyncState $state, array $tasks, array &$dailies, SyncResult $result): array {
		$trashed = [];
		$byKey = [];
		$byUid = [];
		foreach ($tasks as $task) {
			if (!$task->isSubtask()) {
				$byKey[$task->calendarId . '/' . $task->objectUri] = $task;
				$byUid[$task->uid] = $task;
			}
		}
		$listTags = [];
		foreach ($state->lists as $list) {
			$listTags[$list->getCalendarId()] = $list->getListTagId();
		}

		/** @var array<int, bool> $listExists */
		$listExists = [];
		foreach ($state->dailyLinks() as $dailyId => $link) {
			$dailyId = (string)$dailyId;
			$task = $byKey[$link->getCalendarId() . '/' . $link->getObjectUri()] ?? null;
			$daily = $dailies[$dailyId] ?? null;
			if ($daily === null) {
				// Ask for the Daily itself before taking it for deleted.
				$daily = $habitica->getTodo($credentials, $dailyId);
				if ($daily !== null) {
					$dailies[$dailyId] = $daily;
				}
			}

			$moved = $task === null ? ($byUid[(string)$link->getTaskUid()] ?? null) : null;
			if ($moved !== null && $daily !== null) {
				$from = $listTags[$link->getCalendarId()] ?? null;
				$to = $listTags[$moved->calendarId] ?? null;
				$state->dropDailyLink($link);
				$link->setCalendarId($moved->calendarId);
				$link->setObjectUri($moved->objectUri);
				$link->setSyncedAt($this->timeFactory->getTime());
				$this->links->update($link);
				$state->addDailyLink($link);
				if ($to !== null) {
					$tags = array_values(array_unique([...array_diff(TaskMapper::todoTags($daily), $from !== null ? [$from] : []), $to]));
					$habitica->updateDaily($credentials, $dailyId, ['tags' => $tags]);
					$dailies[$dailyId]['tags'] = $tags;
					$result->updatedInHabitica++;
				}
				$result->moved++;
				$this->activity->record($uid, Activity::MOVED, $moved->fields->title);
				continue;
			}

			if ($task !== null && $daily !== null) {
				$tagged = $state->listForTags(TaskMapper::todoTags($daily));
				if ($tagged !== null && $state->isActive($tagged) && $tagged->getCalendarId() !== $link->getCalendarId()
					&& $this->taskLists->moveTask($link->getCalendarId(), $tagged->getCalendarId(), $link->getObjectUri())) {
					$state->dropDailyLink($link);
					$link->setCalendarId($tagged->getCalendarId());
					$link->setSyncedAt($this->timeFactory->getTime());
					$this->links->update($link);
					$state->addDailyLink($link);
					$result->moved++;
					$this->activity->record($uid, Activity::MOVED, $task->fields->title);
				}
				continue;
			}

			// Only a list that syncs and still exists can tell that one of its tasks was deleted;
			// a list that was removed or stopped syncing must not take its Dailies with it.
			$calendarId = $link->getCalendarId();
			if (!$state->isActiveCalendar($calendarId)) {
				continue;
			}
			$listExists[$calendarId] ??= $this->taskLists->exists($calendarId);
			if (!$listExists[$calendarId]) {
				continue;
			}
			if ($task === null && $daily !== null) {
				$habitica->deleteDaily($credentials, $dailyId);
				$result->deletedInHabitica++;
				$this->activity->record($uid, Activity::REMOVED_FROM_HABITICA, Json::stringAt($daily, 'text') ?? '');
			} elseif ($task !== null) {
				$this->taskLists->trashTask($task->calendarId, $task->objectUri);
				$trashed[] = $task->calendarId . '/' . $task->objectUri;
				$result->deletedInNextcloud++;
				$this->activity->record($uid, Activity::TRASHED, $task->fields->title);
			}
			$this->links->deleteForParent($uid, $dailyId);
			$this->links->delete($link);
			$state->dropDailyLink($link);
			unset($dailies[$dailyId]);
			$result->unlinked++;
		}
		return $trashed;
	}

	/**
	 * Replace the counterpart of each linked task that gained or lost its repeat rule, carrying its
	 * fields and checklist over. Habitica can't change a task's type, and an open To-Do's history
	 * has nothing worth keeping.
	 *
	 * @param array{toDaily: list<array{link: Link, task: NextcloudTask, schedule: DailySchedule, approximate: bool}>, toTodo: list<array{link: Link, task: NextcloudTask}>} $replacements
	 * @param array<string, array<array-key, mixed>> $dailies Every Daily by Habitica ID, kept up to date
	 * @throws InvalidCredentialsException
	 */
	private function replace(string $uid, HabiticaClient $habitica, Credentials $credentials, SyncState $state, array $replacements, array &$dailies, int $offset, \DateTimeZone $tz, \DateTimeImmutable $now, SyncResult $result): void {
		$listTags = [];
		foreach ($state->lists as $list) {
			$listTags[$list->getCalendarId()] = $list->getListTagId();
		}

		foreach ($replacements['toDaily'] as ['link' => $link, 'task' => $task, 'schedule' => $schedule, 'approximate' => $approximate]) {
			$listTagId = $listTags[$task->calendarId] ?? null;
			$todoId = (string)$link->getHabiticaId();
			if ($listTagId === null) {
				continue;
			}
			$reminders = $this->newReminders($uid, $task, $tz, $now);
			$daily = $this->pairs->newDaily($uid, $task, $listTagId) + $schedule->toDaily($offset) + ['checklist' => self::checklist($state->todos[$todoId] ?? []), 'reminders' => $reminders['reminders']];
			$alias = Json::stringAt($daily, 'alias');
			unset($daily['alias']);
			$created = $this->swap($uid, $task->fields->title, fn () => $habitica->createDaily($credentials, $daily), fn () => $habitica->deleteTodo($credentials, $todoId), fn (string $id) => $habitica->deleteDaily($credentials, $id), fn (string $id) => $alias !== null ? $habitica->updateDaily($credentials, $id, ['alias' => $alias]) : null, $result);
			if ($created === null) {
				continue;
			}
			$this->links->deleteForParent($uid, $todoId);
			$this->links->delete($link);
			$new = $this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, (string)Json::stringAt($created, 'id'), $task->fields, $reminders['appReminder'], Link::TYPE_DAILY);
			$new->setBaselineHashes(self::dailyBaseline($schedule, $reminders['times']) + $new->baselineHashes());
			$this->remember($new, $this->taskLists->taskData($task->calendarId, $task->objectUri), $tz);
			$state->replaceTodoLink($link, $new);
			$dailies[(string)$new->getHabiticaId()] = $created;
			$this->activity->record($uid, Activity::BECAME_DAILY, $task->fields->title);
			if ($approximate) {
				$this->noteApproximate($uid, $new, $task->fields->title);
			}
		}

		foreach ($replacements['toTodo'] as ['link' => $link, 'task' => $task]) {
			$listTagId = $listTags[$task->calendarId] ?? null;
			$dailyId = (string)$link->getHabiticaId();
			$daily = $dailies[$dailyId] ?? null;
			if ($listTagId === null || $daily === null) {
				continue;
			}
			$new = $this->pairs->newTodo($uid, $task, $listTagId);
			$todo = $new['todo'] + ['checklist' => self::checklist($daily)];
			$alias = Json::stringAt($todo, 'alias');
			unset($todo['alias']);
			$created = $this->swap($uid, $task->fields->title, fn () => $habitica->createTodo($credentials, $todo), fn () => $habitica->deleteDaily($credentials, $dailyId), fn (string $id) => $habitica->deleteTodo($credentials, $id), fn (string $id) => $alias !== null ? $habitica->updateTodo($credentials, $id, ['alias' => $alias]) : null, $result);
			if ($created === null) {
				continue;
			}
			// The Daily's Checklist Item Links go with it; the To-Do's checklist pairs again by title.
			$this->links->deleteForParent($uid, $dailyId);
			$this->links->delete($link);
			$replacement = $this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, (string)Json::stringAt($created, 'id'), $task->fields, $new['appReminder']);
			$state->replaceDailyLink($link, $replacement);
			unset($dailies[$dailyId]);
			$this->activity->record($uid, Activity::BECAME_TODO, $task->fields->title);
		}
	}

	/**
	 * Create the new counterpart, then delete the old one; when that fails, take the new one back
	 * so the task never has two. Habitica keeps an alias to one task, so the new counterpart only
	 * takes the task's alias once the old one is gone.
	 *
	 * @param callable(): array<array-key, mixed> $create
	 * @param callable(): void $deleteOld
	 * @param callable(string): void $deleteNew
	 * @param callable(string): mixed $setAlias
	 * @return array<array-key, mixed>|null The new counterpart, or null when the swap failed
	 * @throws InvalidCredentialsException
	 */
	private function swap(string $uid, string $title, callable $create, callable $deleteOld, callable $deleteNew, callable $setAlias, SyncResult $result): ?array {
		$created = null;
		try {
			$created = $create();
			$deleteOld();
		} catch (InvalidCredentialsException $e) {
			throw $e;
		} catch (HabiticaException $e) {
			$this->logger->warning('Could not replace the Habitica counterpart of a task', ['uid' => $uid, 'exception' => $e]);
			$result->fail($title . ': ' . $e->getMessage());
			$id = $created !== null ? Json::stringAt($created, 'id') : null;
			if ($id !== null) {
				try {
					$deleteNew($id);
				} catch (HabiticaException $e) {
					// Left for the user to remove; the task stays linked to its old counterpart.
					$this->logger->warning('Could not take back a new Habitica counterpart', ['uid' => $uid, 'exception' => $e]);
				}
			}
			return null;
		}
		$id = Json::stringAt($created, 'id');
		try {
			if ($id !== null) {
				$setAlias($id);
			}
		} catch (InvalidCredentialsException $e) {
			throw $e;
		} catch (HabiticaException $e) {
			// The Link holds the pair together; the alias only helps find it again after a reset.
			$this->logger->warning('Could not give a new Habitica counterpart its alias', ['uid' => $uid, 'exception' => $e]);
		}
		$result->createdInHabitica++;
		$result->deletedInHabitica++;
		return $created;
	}

	/**
	 * @return array<string, string> The Schedule and reminder fingerprints of a new Daily's Baseline
	 */
	private static function dailyBaseline(DailySchedule $schedule, ?string $times): array {
		return $times !== null ? [self::SCHEDULE => $schedule->fingerprint(), self::REMINDERS => $times] : [self::SCHEDULE => $schedule->fingerprint()];
	}

	/**
	 * A checklist to carry over to the new counterpart.
	 *
	 * @param array<array-key, mixed> $task A To-Do or Daily
	 * @return list<array{text: string, completed: bool}>
	 */
	private static function checklist(array $task): array {
		$items = [];
		/** @psalm-suppress MixedAssignment */
		foreach (Json::asArray($task['checklist'] ?? null) as $item) {
			$text = is_array($item) ? Json::stringAt($item, 'text') : null;
			if ($text !== null) {
				$items[] = ['text' => $text, 'completed' => is_array($item) && ($item['completed'] ?? false) === true];
			}
		}
		return $items;
	}

	/**
	 * Bring a Daily and its task in step field by field (ADR 0003), the Schedule among them. A rule
	 * Habitica can't express keeps its place in the task: the Daily gets the nearest Schedule, and
	 * only a Schedule changed in Habitica rewrites the rule.
	 *
	 * @param array<array-key, mixed> $daily
	 * @throws HabiticaException
	 * @throws \RuntimeException The task could not be read back for updating
	 */
	private function merge(string $uid, HabiticaClient $habitica, Credentials $credentials, Link $link, NextcloudTask $task, array $daily, int $offset, string $today, \DateTimeZone $tz, \DateTimeImmutable $now, SyncResult $result): void {
		$ended = Occurrences::ended($this->taskLists->taskData($task->calendarId, $task->objectUri) ?? '', $tz);
		if ($task->cancelled || (!$task->isOpen() && !$ended)) {
			return;
		}
		$baseline = $link->baselineHashes();
		$dailyModified = TaskMapper::todoModified($daily);
		$plan = MergePlanner::plan($baseline, $task->fields, $task->lastModified, $this->pairs->todoFields($uid, $daily), $dailyModified, self::FIELDS);

		$ours = $task->repeat !== null ? DailySchedule::fromRule($task->repeat) : null;
		$theirs = DailySchedule::fromDaily($daily, $offset);
		$scheduleHash = $baseline[self::SCHEDULE] ?? null;
		$toNextcloud = null;
		$toHabitica = null;
		$noDays = false;
		$wrote = false;
		if ($ended) {
			// Habitica has no end to a series: due on no days, it stops expecting the Daily.
			$noDays = $theirs !== null;
			$scheduleHash = self::ENDED;
		} elseif ($ours !== null && $theirs === null && $scheduleHash === self::ENDED) {
			// The series resumed, e.g. its end was moved later.
			$toHabitica = $ours['schedule'];
			$scheduleHash = $ours['schedule']->fingerprint();
			if ($ours['approximate']) {
				$this->noteApproximate($uid, $link, $plan->merged->title);
			}
		} elseif ($ours !== null && $theirs !== null) {
			$oursHash = $ours['schedule']->fingerprint();
			$theirsHash = $theirs->fingerprint();
			if ($oursHash !== $theirsHash) {
				// Without a Baseline, Habitica's Schedule stands, unless the task's rule is one
				// Habitica can't express: that rule stays and the Daily gets the nearest Schedule.
				$base = $scheduleHash ?? ($ours['approximate'] ? $theirsHash : $oursHash);
				$oursChanged = $oursHash !== $base;
				$theirsChanged = $theirsHash !== $base;
				$habiticaWins = match (true) {
					$theirsChanged && !$oursChanged => true,
					$oursChanged && !$theirsChanged => false,
					default => $dailyModified > $task->lastModified,
				};
				if ($habiticaWins) {
					$toNextcloud = $theirs;
				} else {
					$toHabitica = $ours['schedule'];
				}
			}
			$scheduleHash = $toNextcloud !== null ? $theirsHash : $oursHash;
			if ($ours['approximate'] && $toNextcloud === null) {
				$this->noteApproximate($uid, $link, $plan->merged->title);
			}
		}

		// Reminders are times of day on a Daily: a task due at a time has its alarms turned into
		// them, while one due on a date alone keeps its alarms to itself.
		$timesHash = $baseline[self::REMINDERS] ?? null;
		$timesToNextcloud = null;
		$timesToHabitica = null;
		$appReminder = $link->getAppReminder();
		if ($task->dueTime !== null && !$ended) {
			$oursTimes = TaskMapper::reminderTimes($task->fields, $tz);
			$theirsTimes = array_values(array_diff(TaskMapper::dailyReminderTimes($daily, $tz), $appReminder !== null ? [$appReminder] : []));
			sort($theirsTimes);
			$oursHash = implode(',', $oursTimes);
			$theirsHash = implode(',', $theirsTimes);
			if ($oursHash !== $theirsHash) {
				// Without a Baseline, Habitica's reminders stand.
				$base = $timesHash ?? $oursHash;
				$habiticaWins = match (true) {
					$theirsHash !== $base && $oursHash === $base => true,
					$oursHash !== $base && $theirsHash === $base => false,
					default => $dailyModified > $task->lastModified,
				};
				if ($habiticaWins) {
					$timesToNextcloud = $theirsTimes;
				} else {
					$timesToHabitica = $oursTimes;
				}
			}
			$timesHash = $timesToNextcloud !== null ? $theirsHash : $oursHash;
			$final = $timesToNextcloud ?? $oursTimes;
			$newAppReminder = $final === [] ? $this->dueTimeReminder($uid, $task, $tz) : null;
			if ($newAppReminder !== $appReminder) {
				$timesToHabitica ??= $final;
				$appReminder = $newAppReminder;
			}
		}

		if ($plan->nextcloud !== [] || $toNextcloud !== null || $timesToNextcloud !== null) {
			$ics = $this->taskLists->taskData($task->calendarId, $task->objectUri) ?? throw new \RuntimeException('The task could not be read');
			if ($plan->nextcloud !== []) {
				$ics = TaskMapper::applyToVTodo($ics, $plan->merged, $plan->nextcloud, $now, $tz, $this->preferences->difficultyMap($uid)) ?? throw new \RuntimeException('The task could not be read');
			}
			if ($toNextcloud !== null) {
				$current = Occurrences::currentDay($ics, $tz) ?? $today;
				$day = $toNextcloud->dueOnOrAfter($current) ?? $current;
				$ics = Occurrences::reschedule($ics, $toNextcloud->repeatRule(), $day, $tz, $now) ?? throw new \RuntimeException('The task could not be read');
			}
			if ($timesToNextcloud !== null) {
				$ics = TaskMapper::applyReminderTimes($ics, $timesToNextcloud, $tz, $now) ?? $ics;
			}
			$this->taskLists->updateTask($task->calendarId, $task->objectUri, $ics);
			$result->updatedInNextcloud++;
			// The app's own write isn't a tick.
			$link->setDailyState(['seen' => Occurrences::read($ics, $tz)] + $link->dailyState());
			$wrote = true;
		}

		$update = $plan->habitica !== [] ? $this->pairs->dailyUpdate($uid, $plan->merged, $plan->habitica, $daily) : [];
		if ($toHabitica !== null) {
			$update += $toHabitica->toDaily($offset);
		}
		if ($timesToHabitica !== null) {
			$update['reminders'] = TaskMapper::dailyReminders([...$timesToHabitica, ...($appReminder !== null ? [$appReminder] : [])], $daily, $tz, $today);
		}
		if ($noDays) {
			$update += self::NO_DAYS;
			$this->activity->record($uid, Activity::SERIES_ENDED, $plan->merged->title);
		}
		if ($update !== []) {
			$habitica->updateDaily($credentials, (string)$link->getHabiticaId(), $update);
			$result->updatedInHabitica++;
		}

		$hashes = $plan->merged->hashes();
		if ($timesHash !== null) {
			$hashes = [self::REMINDERS => $timesHash] + $hashes;
		}
		if ($scheduleHash !== null) {
			$hashes = [self::SCHEDULE => $scheduleHash] + $hashes;
		}
		if ($hashes !== $baseline || $wrote || $appReminder !== $link->getAppReminder()) {
			$link->setBaselineHashes($hashes);
			$link->setAppReminder($appReminder);
			$link->setSyncedAt($this->timeFactory->getTime());
			$this->links->update($link);
		}
	}

	/**
	 * The Daily reminder the app adds at a task's due time, when the user wants one and the task
	 * has no reminders of its own (ADR 0007).
	 *
	 * @return string|null The time of day ("HH:MM", in $tz)
	 */
	private function dueTimeReminder(string $uid, NextcloudTask $task, \DateTimeZone $tz): ?string {
		$due = $task->dueTime !== null ? \DateTimeImmutable::createFromFormat('Y-m-d\\TH:i:s\\Z', $task->dueTime, new \DateTimeZone('UTC')) : false;
		return $due !== false && $this->preferences->dueTimeReminder($uid) ? $due->setTimezone($tz)->format('H:i') : null;
	}

	/**
	 * A new Daily's reminders for a task, and the Due-Time Reminder among them.
	 *
	 * @return array{reminders: list<array{time: string, id?: string}>, appReminder: string|null, times: string|null} $times is the Baseline's fingerprint
	 */
	private function newReminders(string $uid, NextcloudTask $task, \DateTimeZone $tz, \DateTimeImmutable $now): array {
		if ($task->dueTime === null) {
			return ['reminders' => [], 'appReminder' => null, 'times' => null];
		}
		$times = TaskMapper::reminderTimes($task->fields, $tz);
		$appReminder = $times === [] ? $this->dueTimeReminder($uid, $task, $tz) : null;
		return [
			'reminders' => TaskMapper::dailyReminders([...$times, ...($appReminder !== null ? [$appReminder] : [])], [], $tz, $now->setTimezone($tz)->format('Y-m-d')),
			'appReminder' => $appReminder,
			'times' => implode(',', $times),
		];
	}

	/**
	 * Say once per Link that the Daily's Schedule only approximates the task's rule.
	 */
	private function noteApproximate(string $uid, Link $link, string $title): void {
		$state = $link->dailyState();
		if ($state['approximate']) {
			return;
		}
		$link->setDailyState(['approximate' => true] + $state);
		$this->links->update($link);
		$this->activity->record($uid, Activity::APPROXIMATED, $title);
	}

	/**
	 * Note how a newly linked task looks, so a later sync can tell when a client ticks it off.
	 */
	private function remember(Link $link, ?string $ics, \DateTimeZone $tz): void {
		if ($ics === null) {
			return;
		}
		$link->setDailyState(['day' => null, 'from' => null, 'to' => null, 'held' => null, 'missed' => null, 'approximate' => false, 'seen' => Occurrences::read($ics, $tz)]);
		$this->links->update($link);
	}

	/**
	 * Bring one Daily and its task in step on completion. A task a client ticked off scores its
	 * Daily, at most once per Habitica Day; ticked for a Habitica Day that hasn't begun, it is held
	 * until that day begins. A Daily ticked in Habitica moves its task to the next occurrence;
	 * un-ticking it on the same Habitica Day moves it back, unless the task has moved since. An
	 * occurrence Habitica's reset passed without a tick is missed when Habitica counted it so, and
	 * moves on unless the user keeps missed occurrences open.
	 *
	 * @param array<array-key, mixed> $daily
	 * @return bool Whether the task moved on to a later occurrence
	 * @throws HabiticaException
	 * @throws \RuntimeException The task could not be read back for updating
	 */
	private function completion(string $uid, HabiticaClient $habitica, Credentials $credentials, Link $link, NextcloudTask $task, array $daily, string $today, string $tickDay, int $offset, int $dayStart, \DateTimeZone $tz, \DateTimeImmutable $now, SyncResult $result): bool {
		$state = $link->dailyState();
		$stored = $link->getCompletion();
		$forward = false;
		$completed = ($daily['completed'] ?? false) === true;
		$ics = $this->taskLists->taskData($task->calendarId, $task->objectUri) ?? throw new \RuntimeException('The task could not be read');
		$reading = Occurrences::read($ics, $tz);

		if ($state['held'] !== null && $tickDay >= $state['held']) {
			if ($state['day'] !== $tickDay && !$completed) {
				$this->pairs->scoreDaily($habitica, $credentials, $uid, (string)$link->getHabiticaId(), $task->fields->title);
				$result->completedInHabitica++;
				$completed = true;
			}
			$state = ['day' => $tickDay, 'from' => null, 'to' => null, 'held' => null] + $state;
		}
		$doneToday = $state['day'] === $tickDay;
		$ticked = Occurrences::tickedOn($state['seen'], $reading, $ics, $tz);

		if ($ticked !== null) {
			$forward = $reading['current'] !== null && $state['seen'] !== null && $state['seen']['current'] !== null && $reading['current'] > $state['seen']['current'];
			if ($today > $tickDay && $ticked >= $today) {
				// Habitica only begins a day when one of its apps runs the reset; scoring before that
				// would credit the day before.
				$state['held'] = $today;
			} elseif (!$doneToday) {
				// Ticked on both sides since the last sync: Habitica already has it.
				if (!$completed) {
					$this->pairs->scoreDaily($habitica, $credentials, $uid, (string)$link->getHabiticaId(), $task->fields->title);
					$result->completedInHabitica++;
				}
				$state = ['day' => $tickDay, 'from' => null, 'to' => null] + $state;
			}
		} elseif ($completed && !$doneToday) {
			// A task already showing a later occurrence has nothing left to complete.
			$due = $reading['current'] !== null && $reading['current'] <= $tickDay && !$reading['done'];
			$moved = $due ? Occurrences::moveForward($ics, $tickDay, $tz, $now) : null;
			// The last occurrence done: the whole series is.
			$written = $moved['ics'] ?? ($due && Occurrences::hasEnd($ics) ? Occurrences::complete($ics, $now) : null);
			if ($written !== null) {
				$forward = $moved !== null;
				$this->taskLists->updateTask($task->calendarId, $task->objectUri, $written);
				$result->updatedInNextcloud++;
				$this->activity->record($uid, Activity::COMPLETED_FROM_HABITICA, $task->fields->title);
				$reading = Occurrences::read($written, $tz);
			}
			$state = ['day' => $tickDay, 'from' => $moved['from'] ?? null, 'to' => $moved['to'] ?? null] + $state;
		} elseif (!$completed && $doneToday) {
			if ($state['from'] !== null && $reading['current'] === $state['to']) {
				$restored = Occurrences::moveTo($ics, $state['from'], $tz, $now) ?? throw new \RuntimeException('The task could not be read');
				$this->taskLists->updateTask($task->calendarId, $task->objectUri, $restored);
				$result->updatedInNextcloud++;
				$reading = Occurrences::read($restored, $tz);
			}
			$state = ['day' => null, 'from' => null, 'to' => null] + $state;
		} elseif (!$completed && !$reading['done'] && $reading['current'] !== null && $reading['current'] < $tickDay && $reading['current'] !== $state['missed'] && !Occurrences::ended($ics, $tz)) {
			// Habitica's reset has passed the occurrence without a tick. Whether that counted as a miss
			// is Habitica's call, and only its history tells: it may not have been due that day.
			$state['missed'] = $reading['current'];
			if (DailyHistory::missedAfter($daily, $reading['current'], $offset, $dayStart)) {
				$moved = $this->preferences->moveMissed($uid) ? Occurrences::moveForward($ics, HabiticaDay::previous($tickDay), $tz, $now) : null;
				if ($moved !== null) {
					$forward = true;
					$this->taskLists->updateTask($task->calendarId, $task->objectUri, $moved['ics']);
					$result->updatedInNextcloud++;
					$reading = Occurrences::read($moved['ics'], $tz);
				}
				if ($this->preferences->noteMissed($uid)) {
					$this->activity->record($uid, Activity::MISSED, $task->fields->title);
				}
			}
		}

		// What the task looks like now, the app's own moves included, so they aren't taken for ticks.
		$state['seen'] = $reading;
		$link->setDailyState($state);
		if ($link->getCompletion() !== $stored) {
			$link->setSyncedAt($this->timeFactory->getTime());
			$this->links->update($link);
		}
		return $forward;
	}

	/**
	 * Open every ticked Subtask again.
	 *
	 * @param list<NextcloudTask> $subtasks
	 * @throws \RuntimeException A Subtask could not be read back for updating
	 */
	private function untick(array $subtasks, \DateTimeImmutable $now, SyncResult $result): void {
		foreach ($subtasks as $subtask) {
			if (!$subtask->fields->completed) {
				continue;
			}
			$ics = $this->taskLists->taskData($subtask->calendarId, $subtask->objectUri);
			$open = $ics !== null ? TaskMapper::applyToVTodo($ics, $subtask->fields->with(TaskFields::COMPLETED, new TaskFields('')), [TaskFields::COMPLETED], $now) : null;
			if ($open === null) {
				throw new \RuntimeException('The Subtask could not be read');
			}
			$this->taskLists->updateTask($subtask->calendarId, $subtask->objectUri, $open);
			$result->updatedInNextcloud++;
		}
	}

	/**
	 * Every Daily by Habitica ID.
	 *
	 * @return array<string, array<array-key, mixed>>
	 * @throws HabiticaException
	 */
	private function dailies(HabiticaClient $habitica, Credentials $credentials): array {
		$dailies = [];
		foreach ($habitica->listDailies($credentials) as $daily) {
			$id = Json::stringAt($daily, 'id');
			if ($id !== null) {
				$dailies[$id] = $daily;
			}
		}
		return $dailies;
	}

	/**
	 * @param array{timezoneOffset: int, dayStart: int, lastCron: int|null} $settings
	 * @param array<string, array<array-key, mixed>> $dailies Every Daily by Habitica ID
	 * @param list<NextcloudTask> $tasks
	 * @param array<array-key, mixed>|null $openTodos Open To-Dos by Habitica ID, when known
	 * @return array{plan: DailyPlan, today: string, tickDay: string, offset: int} Today's Habitica Day by the clock, the one ticks count for, and Habitica's time zone offset
	 */
	private function load(array $settings, array $dailies, SyncState $state, array $tasks, ?array $openTodos): array {
		$unlinkedDailies = array_filter($dailies, fn (string $id): bool => $state->linkForDaily($id) === null, ARRAY_FILTER_USE_KEY);
		$unlinked = array_values(array_filter($tasks, fn (NextcloudTask $task): bool => $state->linkForTask($task->calendarId, $task->objectUri) === null));
		$time = $this->timeFactory->getTime();

		return [
			'plan' => DailyPlanner::plan($state->lists, $unlinked, $unlinkedDailies, $settings['timezoneOffset'], DailyPlanner::replacements($state->existingLinks(), $state->dailyLinks(), $tasks, $openTodos)),
			'today' => HabiticaDay::at($time, $settings['timezoneOffset'], $settings['dayStart']),
			'tickDay' => HabiticaDay::current($time, $settings['lastCron'], $settings['timezoneOffset'], $settings['dayStart']),
			'offset' => $settings['timezoneOffset'],
		];
	}

}
