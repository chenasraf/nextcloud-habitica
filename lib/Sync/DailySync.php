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
 * Daily a Recurring Task of its own, and moves a Recurring Task forward when its Daily is ticked.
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
				$this->completion($uid, $link, $task, $daily, $tickDay, $tz, $now, $result);
			} catch (\Exception $e) {
				$this->logger->warning('Could not bring a recurring task in step with its Daily', ['uid' => $uid, 'exception' => $e]);
				$result->fail($task->fields->title . ': ' . $e->getMessage());
			}
		}

		foreach ($plan->matches as $match) {
			$task = $match['task'];
			$link = $this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, $match['dailyId'], $task->fields, null, Link::TYPE_DAILY);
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
			try {
				$this->taskLists->createTask($list->getCalendarId(), $objectUri, TaskMapper::newRecurringVTodo($fields, $taskUid, $now, $schedule->repeatRule(), $day, $tz, $difficulty));
			} catch (\Exception $e) {
				$this->logger->warning('Could not create a recurring task for a Habitica Daily', ['uid' => $uid, 'exception' => $e]);
				$result->fail($fields->title . ': ' . $e->getMessage());
				continue;
			}
			$state->addDailyLink($this->pairs->link($uid, $list->getCalendarId(), $objectUri, $taskUid, $dailyId, $fields, null, Link::TYPE_DAILY));
			$result->createdInNextcloud++;
			$this->activity->record($uid, Activity::ADDED_FROM_HABITICA, $fields->title);
		}
	}

	/**
	 * A Daily ticked in Habitica moves its task to the next occurrence; un-ticking it on the same
	 * Habitica Day moves it back, unless the task has moved since.
	 *
	 * @param array<array-key, mixed> $daily
	 * @throws \RuntimeException The task could not be read back for updating
	 */
	private function completion(string $uid, Link $link, NextcloudTask $task, array $daily, string $tickDay, \DateTimeZone $tz, \DateTimeImmutable $now, SyncResult $result): void {
		$completed = ($daily['completed'] ?? false) === true;
		$last = $link->dailyCompletion();
		$doneToday = $last !== null && $last['day'] === $tickDay;
		if ($completed === $doneToday) {
			return;
		}

		$ics = $this->taskLists->taskData($task->calendarId, $task->objectUri) ?? throw new \RuntimeException('The task could not be read');
		if ($completed) {
			$current = Occurrences::currentDay($ics, $tz);
			// A task already showing a later occurrence has nothing left to complete.
			$moved = $current !== null && $current <= $tickDay ? Occurrences::moveForward($ics, $tickDay, $tz, $now) : null;
			if ($moved !== null) {
				$this->taskLists->updateTask($task->calendarId, $task->objectUri, $moved['ics']);
				$result->updatedInNextcloud++;
				$this->activity->record($uid, Activity::COMPLETED, $task->fields->title);
			}
			$link->setDailyCompletion($tickDay, $moved['from'] ?? null, $moved['to'] ?? null);
		} else {
			if ($last !== null && $last['from'] !== null && Occurrences::currentDay($ics, $tz) === $last['to']) {
				$restored = Occurrences::moveTo($ics, $last['from'], $tz, $now) ?? throw new \RuntimeException('The task could not be read');
				$this->taskLists->updateTask($task->calendarId, $task->objectUri, $restored);
				$result->updatedInNextcloud++;
			}
			$link->setDailyCompletion(null);
		}
		$link->setSyncedAt($this->timeFactory->getTime());
		$this->links->update($link);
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
