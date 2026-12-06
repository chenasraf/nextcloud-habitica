<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Db\LinkMapper;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Service\UserPreferences;
use OCA\Habitica\Sync\SyncRunner;
use OCA\Habitica\Sync\TaskMapper;
use OCA\Habitica\Tasks\TaskListStore;
use OCA\Habitica\Util\Json;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Turning Dailies sync on (after reviewing what it will do) and off.
 *
 * @psalm-api
 * @psalm-import-type HabiticaDailiesPreview from ResponseDefinitions
 * @psalm-import-type HabiticaSyncResult from ResponseDefinitions
 */
final class DailiesController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private SyncRunner $runner,
		private UserPreferences $preferences,
		private LinkMapper $links,
		private TaskListStore $taskLists,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Preview what syncing Dailies would do now
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaDailiesPreview, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or Habitica rejected its credentials
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Preview returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/dailies/preview')]
	#[NoAdminRequired]
	public function preview(): DataResponse {
		$uid = $this->requireUser();
		$plan = $this->guard(fn () => $this->runner->previewDailies($uid));

		$names = [];
		foreach ($this->taskLists->writableTaskLists($uid) as $list) {
			$names[$list['id']] = $list['name'];
		}
		$matched = [];
		foreach ($plan->matches as ['task' => $task]) {
			$matched[] = ['title' => $task->fields->title, 'list' => $names[$task->calendarId] ?? ''];
		}
		$toNextcloud = [];
		foreach ($plan->toNextcloud as ['daily' => $daily, 'list' => $list]) {
			$toNextcloud[] = ['title' => TaskMapper::todoFields($daily)->title, 'list' => $names[$list->getCalendarId()] ?? ''];
		}
		$neverDue = [];
		foreach ($plan->neverDue as $daily) {
			$neverDue[] = Json::stringAt($daily, 'text') ?? '';
		}
		$toHabitica = [];
		foreach ($plan->toHabitica as ['task' => $task, 'approximate' => $approximate]) {
			$toHabitica[] = ['title' => $task->fields->title, 'list' => $names[$task->calendarId] ?? '', 'approximate' => $approximate];
		}
		$replaced = [];
		foreach ($plan->toDaily as ['task' => $task, 'approximate' => $approximate]) {
			$replaced[] = ['title' => $task->fields->title, 'list' => $names[$task->calendarId] ?? '', 'approximate' => $approximate];
		}
		return new DataResponse(['matched' => $matched, 'to_nextcloud' => $toNextcloud, 'to_habitica' => $toHabitica, 'replaced' => $replaced, 'never_due' => $neverDue]);
	}

	/**
	 * Turn Dailies sync on and sync
	 *
	 * @return DataResponse<Http::STATUS_OK, array{result: HabiticaSyncResult}, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or Habitica rejected its credentials
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Dailies sync turned on; the sync may have been already running
	 */
	#[ApiRoute(verb: 'POST', url: '/api/dailies')]
	#[NoAdminRequired]
	public function enable(): DataResponse {
		$uid = $this->requireUser();
		$this->preferences->setDailies($uid, true);
		$result = $this->guard(fn () => $this->runner->run($uid));
		return new DataResponse(['result' => $result->toArray()]);
	}

	/**
	 * Turn Dailies sync off; Dailies and their tasks stay as they are
	 *
	 * @return DataResponse<Http::STATUS_OK, array{dailies: false}, array{}>
	 *
	 * 200: Dailies sync turned off
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/dailies')]
	#[NoAdminRequired]
	public function disable(): DataResponse {
		$uid = $this->requireUser();
		$this->preferences->setDailies($uid, false);
		$this->links->deleteDailiesForUser($uid);
		return new DataResponse(['dailies' => false]);
	}

	/**
	 * @template T
	 * @param callable(): T $action
	 * @return T
	 * @throws OCSBadRequestException
	 * @throws OCSException
	 */
	private function guard(callable $action): mixed {
		try {
			return $action();
		} catch (NotConnectedException) {
			throw new OCSBadRequestException($this->l10n->t('Connect your Habitica account first.'));
		} catch (InvalidCredentialsException) {
			throw new OCSBadRequestException($this->l10n->t('Habitica no longer accepts your User ID and API Token. Please connect your account again.'));
		} catch (HabiticaException) {
			throw new OCSException($this->l10n->t('Habitica could not be reached. Please try again later.'), Http::STATUS_BAD_GATEWAY);
		}
	}

	private function requireUser(): string {
		if ($this->userId === null) {
			throw new OCSException('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		return $this->userId;
	}
}
