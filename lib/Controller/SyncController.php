<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Db\Delivery;
use OCA\Habitica\Db\DeliveryMapper;
use OCA\Habitica\Db\SyncedListMapper;
use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Service\CredentialStore;
use OCA\Habitica\Service\NotConnectedException;
use OCA\Habitica\Service\WebhookService;
use OCA\Habitica\Sync\SyncRunner;
use OCA\Habitica\Sync\TaskMapper;
use OCA\Habitica\Tasks\TaskListStore;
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
 * @psalm-api
 * @psalm-import-type HabiticaStatus from ResponseDefinitions
 * @psalm-import-type HabiticaWebhook from ResponseDefinitions
 * @psalm-import-type HabiticaSyncResult from ResponseDefinitions
 * @psalm-import-type HabiticaSyncPreview from ResponseDefinitions
 */
final class SyncController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private CredentialStore $credentials,
		private SyncedListMapper $syncedLists,
		private SyncRunner $runner,
		private TaskListStore $taskLists,
		private WebhookService $webhooks,
		private DeliveryMapper $deliveries,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the current user's sync status
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaStatus, array{}>
	 *
	 * 200: Status returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/status')]
	#[NoAdminRequired]
	public function status(): DataResponse {
		return new DataResponse($this->currentStatus());
	}

	/**
	 * Sync the current user's tasks with Habitica now
	 *
	 * @return DataResponse<Http::STATUS_OK, array{result: HabiticaSyncResult, status: HabiticaStatus}, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or Habitica rejected its credentials
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Sync finished, or was already running
	 */
	#[ApiRoute(verb: 'POST', url: '/api/sync')]
	#[NoAdminRequired]
	public function sync(): DataResponse {
		$uid = $this->requireUser();
		$result = $this->guard(fn () => $this->runner->run($uid));
		return new DataResponse(['result' => $result->toArray(), 'status' => $this->currentStatus()]);
	}

	/**
	 * Preview the First Sync of task lists that have not synced yet
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaSyncPreview, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or Habitica rejected its credentials
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Preview returned; empty when no task list is waiting
	 */
	#[ApiRoute(verb: 'GET', url: '/api/first-sync')]
	#[NoAdminRequired]
	public function preview(): DataResponse {
		$uid = $this->requireUser();
		$plan = $this->guard(fn () => $this->runner->preview($uid));

		$names = [];
		foreach ($this->taskLists->writableTaskLists($uid) as $list) {
			$names[$list['id']] = $list['name'];
		}
		$listName = fn (int $calendarId): string => $names[$calendarId] ?? '';

		$pending = [];
		foreach ($this->syncedLists->findForUser($uid) as $list) {
			if ($list->getFirstSyncedAt() === null) {
				$pending[] = $listName($list->getCalendarId());
			}
		}

		return new DataResponse([
			'lists' => $pending,
			'matched' => array_map(fn (array $m) => ['title' => $m['task']->fields->title, 'list' => $listName($m['task']->calendarId)], $plan->matches),
			'to_habitica' => array_map(fn ($task) => ['title' => $task->fields->title, 'list' => $listName($task->calendarId)], $plan->toHabitica),
			'to_nextcloud' => array_map(fn (array $item) => ['title' => TaskMapper::todoFields($item['todo'])->title, 'list' => $listName($item['list']->getCalendarId())], $plan->toNextcloud),
		]);
	}

	/**
	 * Confirm the First Sync of task lists that have not synced yet, and sync
	 *
	 * @return DataResponse<Http::STATUS_OK, array{result: HabiticaSyncResult, status: HabiticaStatus}, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or Habitica rejected its credentials
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: First Sync done, or a sync was already running
	 */
	#[ApiRoute(verb: 'POST', url: '/api/first-sync')]
	#[NoAdminRequired]
	public function confirm(): DataResponse {
		$uid = $this->requireUser();
		$result = $this->guard(fn () => $this->runner->run($uid, true));
		return new DataResponse(['result' => $result->toArray(), 'status' => $this->currentStatus()]);
	}

	/**
	 * Get how Habitica's calls to this server for the current user are doing
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaWebhook, array{}>
	 *
	 * 200: The webhook's state and its most recent deliveries, newest first
	 */
	#[ApiRoute(verb: 'GET', url: '/api/webhook')]
	#[NoAdminRequired]
	public function webhook(): DataResponse {
		return new DataResponse($this->currentWebhook($this->requireUser()));
	}

	/**
	 * Check the current user's webhook now, registering or repairing it as needed
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaWebhook, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or Habitica rejected its credentials
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Webhook checked
	 */
	#[ApiRoute(verb: 'POST', url: '/api/webhook')]
	#[NoAdminRequired]
	public function checkWebhook(): DataResponse {
		$uid = $this->requireUser();
		$credentials = $this->credentials->get($uid);
		if ($credentials === null) {
			throw new OCSBadRequestException($this->l10n->t('Connect your Habitica account first.'));
		}
		$this->guard(fn () => $this->webhooks->ensure($uid, $credentials));
		return new DataResponse($this->currentWebhook($uid));
	}

	/**
	 * @return HabiticaWebhook
	 */
	private function currentWebhook(string $uid): array {
		$deliveries = [];
		foreach ($this->deliveries->findForUser($uid) as $delivery) {
			$outcome = $delivery->getOutcome();
			$deliveries[] = [
				'at' => $delivery->getReceivedAt(),
				'outcome' => in_array($outcome, [Delivery::SYNCED, Delivery::BUSY], true) ? $outcome : Delivery::FAILED,
				'duration_ms' => $delivery->getDurationMs(),
				'error' => $delivery->getError(),
			];
		}
		return ['state' => $this->webhooks->state($uid), 'deliveries' => $deliveries];
	}

	/**
	 * Forget how the current user's tasks pair with Habitica, so they pair again after the First Sync review
	 *
	 * @return DataResponse<Http::STATUS_OK, array{removed: int, status: HabiticaStatus}, array{}>
	 * @throws OCSException A sync is running
	 *
	 * 200: Links removed; every task list awaits its First Sync review
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/links')]
	#[NoAdminRequired]
	public function resetLinks(): DataResponse {
		$uid = $this->requireUser();
		$removed = $this->runner->resetLinks($uid);
		if ($removed === null) {
			throw new OCSException($this->l10n->t('A sync is running. Please try again in a moment.'), Http::STATUS_CONFLICT);
		}
		return new DataResponse(['removed' => $removed, 'status' => $this->currentStatus()]);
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

	/**
	 * @return HabiticaStatus
	 */
	private function currentStatus(): array {
		$uid = $this->requireUser();
		$connected = $this->credentials->get($uid) !== null;
		$lists = $connected ? $this->syncedLists->findForUser($uid) : [];
		return [
			'connected' => $connected,
			'username' => $connected ? $this->credentials->getUsername($uid) : null,
			'synced_lists' => count($lists),
			'pending_lists' => count(array_filter($lists, fn ($list) => $list->getFirstSyncedAt() === null)),
			'last_sync_at' => $connected ? $this->runner->lastSyncAt($uid) : null,
			'last_error' => $connected ? $this->runner->lastError($uid) : null,
			'webhook' => $connected ? $this->webhooks->state($uid) : null,
		];
	}

	private function requireUser(): string {
		if ($this->userId === null) {
			throw new OCSException('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		return $this->userId;
	}
}
