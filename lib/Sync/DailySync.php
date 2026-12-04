<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Sync;

use OCA\Habitica\Db\Activity;
use OCA\Habitica\Db\Link;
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
 * The Dailies part of a sync pass (ADR 0010): links Dailies to same-titled Recurring Tasks and
 * gives every other Daily a Recurring Task of its own.
 */
class DailySync {
	public function __construct(
		private PairSync $pairs,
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
		['plan' => $plan, 'today' => $today] = $this->load($habitica, $credentials, $state, $tasks);

		foreach ($plan->matches as $match) {
			$task = $match['task'];
			$link = $this->pairs->link($uid, $task->calendarId, $task->objectUri, $task->uid, $match['dailyId'], $task->fields, null, Link::TYPE_DAILY);
			$state->addDailyLink($link);
			$result->linked++;
		}

		$tz = $this->preferences->timezone($uid);
		$difficulty = $this->preferences->difficultyMap($uid);
		$now = \DateTimeImmutable::createFromFormat('U', (string)$this->timeFactory->getTime()) ?: new \DateTimeImmutable();
		foreach ($plan->toNextcloud as ['daily' => $daily, 'schedule' => $schedule, 'list' => $list]) {
			// A Daily already done today next comes due after today.
			$from = ($daily['completed'] ?? false) === true ? HabiticaDay::next($today) : $today;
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
	 * @param list<NextcloudTask> $tasks
	 * @return array{plan: DailyPlan, today: string}
	 * @throws HabiticaException
	 */
	private function load(HabiticaClient $habitica, Credentials $credentials, SyncState $state, array $tasks): array {
		$settings = $habitica->getDaySettings($credentials);
		$dailies = [];
		foreach ($habitica->listDailies($credentials) as $daily) {
			$id = Json::stringAt($daily, 'id');
			if ($id !== null && $state->linkForDaily($id) === null) {
				$dailies[$id] = $daily;
			}
		}
		$unlinked = array_values(array_filter($tasks, fn (NextcloudTask $task): bool => $state->linkForTask($task->calendarId, $task->objectUri) === null));

		return [
			'plan' => DailyPlanner::plan($state->lists, $unlinked, $dailies, $settings['timezoneOffset']),
			'today' => HabiticaDay::at($this->timeFactory->getTime(), $settings['timezoneOffset'], $settings['dayStart']),
		];
	}
}
