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
 * Daily a Recurring Task of its own, and keeps each pair in step as either side is ticked off.
 */
class DailySync {
	public function __construct(
		private PairSync $pairs,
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
		return $this->load($habitica, $credentials, $state, $tasks)['plan'];
	}

	/**
	 * @param list<NextcloudTask> $tasks Every task in the active Synced Lists
	 * @throws HabiticaException
	 */
	public function pass(string $uid, HabiticaClient $habitica, Credentials $credentials, SyncState $state, array $tasks, SyncResult $result): void {
		['plan' => $plan, 'dailies' => $dailies, 'today' => $today, 'tickDay' => $tickDay] = $this->load($habitica, $credentials, $state, $tasks);
		$tz = $this->preferences->timezone($uid);
		$now = \DateTimeImmutable::createFromFormat('U', (string)$this->timeFactory->getTime()) ?: new \DateTimeImmutable();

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
				$this->completion($uid, $habitica, $credentials, $link, $task, $daily, $today, $tickDay, $tz, $now, $result);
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
			$this->remember($link, $ics, $tz);
			$state->addDailyLink($link);
			$result->createdInNextcloud++;
			$this->activity->record($uid, Activity::ADDED_FROM_HABITICA, $fields->title);
		}
	}

	/**
	 * Note how a newly linked task looks, so a later sync can tell when a client ticks it off.
	 */
	private function remember(Link $link, ?string $ics, \DateTimeZone $tz): void {
		if ($ics === null) {
			return;
		}
		$link->setDailyState(['day' => null, 'from' => null, 'to' => null, 'held' => null, 'missed' => null, 'seen' => Occurrences::read($ics, $tz)]);
		$this->links->update($link);
	}

	/**
	 * Bring one Daily and its task in step on completion. A task a client ticked off scores its
	 * Daily, at most once per Habitica Day; ticked for a Habitica Day that hasn't begun, it is held
	 * until that day begins. A Daily ticked in Habitica moves its task to the next occurrence;
	 * un-ticking it on the same Habitica Day moves it back, unless the task has moved since. An
	 * occurrence Habitica's reset passed without a tick is missed, and moves on unless the user
	 * keeps missed occurrences open.
	 *
	 * @param array<array-key, mixed> $daily
	 * @throws HabiticaException
	 * @throws \RuntimeException The task could not be read back for updating
	 */
	private function completion(string $uid, HabiticaClient $habitica, Credentials $credentials, Link $link, NextcloudTask $task, array $daily, string $today, string $tickDay, \DateTimeZone $tz, \DateTimeImmutable $now, SyncResult $result): void {
		$state = $link->dailyState();
		$stored = $link->getCompletion();
		$completed = ($daily['completed'] ?? false) === true;
		$ics = $this->taskLists->taskData($task->calendarId, $task->objectUri) ?? throw new \RuntimeException('The task could not be read');
		$reading = Occurrences::read($ics, $tz);

		if ($state['held'] !== null && $tickDay >= $state['held']) {
			if ($state['day'] !== $tickDay && !$completed) {
				$this->pairs->scoreDaily($habitica, $credentials, $uid, (string)$link->getHabiticaId(), $task->fields->title);
				$result->completedInHabitica++;
				$completed = true;
			}
			$state = ['day' => $tickDay, 'from' => null, 'to' => null, 'held' => null, 'missed' => $state['missed'], 'seen' => $state['seen']];
		}
		$doneToday = $state['day'] === $tickDay;
		$ticked = Occurrences::tickedOn($state['seen'], $reading, $ics, $tz);

		if ($ticked !== null) {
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
				$state = ['day' => $tickDay, 'from' => null, 'to' => null, 'held' => $state['held'], 'missed' => $state['missed'], 'seen' => $state['seen']];
			}
		} elseif ($completed && !$doneToday) {
			// A task already showing a later occurrence has nothing left to complete.
			$moved = $reading['current'] !== null && $reading['current'] <= $tickDay ? Occurrences::moveForward($ics, $tickDay, $tz, $now) : null;
			if ($moved !== null) {
				$this->taskLists->updateTask($task->calendarId, $task->objectUri, $moved['ics']);
				$result->updatedInNextcloud++;
				$this->activity->record($uid, Activity::COMPLETED, $task->fields->title);
				$reading = Occurrences::read($moved['ics'], $tz);
			}
			$state = ['day' => $tickDay, 'from' => $moved['from'] ?? null, 'to' => $moved['to'] ?? null, 'held' => $state['held'], 'missed' => $state['missed'], 'seen' => $state['seen']];
		} elseif (!$completed && $doneToday) {
			if ($state['from'] !== null && $reading['current'] === $state['to']) {
				$restored = Occurrences::moveTo($ics, $state['from'], $tz, $now) ?? throw new \RuntimeException('The task could not be read');
				$this->taskLists->updateTask($task->calendarId, $task->objectUri, $restored);
				$result->updatedInNextcloud++;
				$reading = Occurrences::read($restored, $tz);
			}
			$state = ['day' => null, 'from' => null, 'to' => null, 'held' => $state['held'], 'missed' => $state['missed'], 'seen' => $state['seen']];
		} elseif (!$completed && !$reading['done'] && $reading['current'] !== null && $reading['current'] < $tickDay && $reading['current'] !== $state['missed']) {
			// Habitica's reset has passed the occurrence without a tick: it counted the Daily as missed.
			$state['missed'] = $reading['current'];
			$moved = $this->preferences->moveMissed($uid) ? Occurrences::moveForward($ics, HabiticaDay::previous($tickDay), $tz, $now) : null;
			if ($moved !== null) {
				$this->taskLists->updateTask($task->calendarId, $task->objectUri, $moved['ics']);
				$result->updatedInNextcloud++;
				$reading = Occurrences::read($moved['ics'], $tz);
			}
			if ($this->preferences->noteMissed($uid)) {
				$this->activity->record($uid, Activity::MISSED, $task->fields->title);
			}
		}

		// What the task looks like now, the app's own moves included, so they aren't taken for ticks.
		$state['seen'] = $reading;
		$link->setDailyState($state);
		if ($link->getCompletion() !== $stored) {
			$link->setSyncedAt($this->timeFactory->getTime());
			$this->links->update($link);
		}
	}

	/**
	 * @param list<NextcloudTask> $tasks
	 * @return array{plan: DailyPlan, dailies: array<string, array<array-key, mixed>>, today: string, tickDay: string}
	 *                                                                                                                 Every Daily by ID; today's Habitica Day by the clock, and the one ticks count for
	 * @throws HabiticaException
	 */
	private function load(HabiticaClient $habitica, Credentials $credentials, SyncState $state, array $tasks): array {
		$settings = $habitica->getDaySettings($credentials);
		$dailies = [];
		$unlinkedDailies = [];
		foreach ($habitica->listDailies($credentials) as $daily) {
			$id = Json::stringAt($daily, 'id');
			if ($id === null) {
				continue;
			}
			$dailies[$id] = $daily;
			if ($state->linkForDaily($id) === null) {
				$unlinkedDailies[$id] = $daily;
			}
		}
		$unlinked = array_values(array_filter($tasks, fn (NextcloudTask $task): bool => $state->linkForTask($task->calendarId, $task->objectUri) === null));
		$time = $this->timeFactory->getTime();

		return [
			'plan' => DailyPlanner::plan($state->lists, $unlinked, $unlinkedDailies, $settings['timezoneOffset']),
			'dailies' => $dailies,
			'today' => HabiticaDay::at($time, $settings['timezoneOffset'], $settings['dayStart']),
			'tickDay' => HabiticaDay::current($time, $settings['lastCron'], $settings['timezoneOffset'], $settings['dayStart']),
		];
	}
}
