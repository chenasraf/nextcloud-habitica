<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Service\HabiticaService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** @psalm-api */
final class ApiController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private HabiticaService $habiticaService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * POST /api/webhook
	 *
	 * Handle incoming webhook events from Habitica API.
	 * This is a public endpoint that handles incoming events for processing.
	 *
	 * @param mixed $data Webhook payload from Habitica
	 *
	 * @return DataResponse<Http::STATUS_OK, array{
	 *   success: bool,
	 *   message: string
	 * }, array{}>
	 *
	 * 200: Webhook received successfully.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/webhook')]
	#[NoCSRFRequired]
	#[PublicPage]
	public function webhook(mixed $data = []): DataResponse {
		// Log the incoming webhook event
		$this->logger->info('Habitica webhook received', [
			'data' => $data,
			'headers' => [
				'x-client-id' => $this->request->getHeader('x-client-id'),
				'x-webhook-id' => $this->request->getHeader('x-webhook-id'),
				'user-agent' => $this->request->getHeader('user-agent'),
			],
		]);

		// Return success response
		return new DataResponse([
			'success' => true,
			'message' => 'Webhook received',
		]);
	}

	/**
	 * POST /api/sync
	 *
	 * Sync tasks between CalDAV and Habitica.
	 *
	 * @param string $direction Sync direction: 'both' (default), 'caldav-to-habitica', or 'habitica-to-caldav'
	 *
	 * @return DataResponse<Http::STATUS_OK, array{
	 *   success: bool,
	 *   direction: string,
	 *   caldav_to_habitica?: array{
	 *     created: int,
	 *     failed: int,
	 *     skipped: int,
	 *     results: list<array{task: array<string, mixed>, success: bool, habitica_id: string|null, error: string|null}>
	 *   },
	 *   habitica_to_caldav?: array{
	 *     created: int,
	 *     updated: int,
	 *     failed: int,
	 *     skipped: int,
	 *     results: list<array{task: array<string, mixed>, success: bool, caldav_uri: string|null, error: string|null}>
	 *   }
	 * }, array{}>
	 *
	 * 200: Sync completed successfully.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/sync')]
	#[NoAdminRequired]
	public function sync(string $direction = 'both'): DataResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new DataResponse([
				'success' => false,
				'error' => 'User not authenticated',
			], Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();

		// Validate direction parameter
		$validDirections = ['both', 'caldav-to-habitica', 'habitica-to-caldav'];
		if (!in_array($direction, $validDirections)) {
			return new DataResponse([
				'success' => false,
				'error' => 'Invalid direction. Must be one of: ' . implode(', ', $validDirections),
			], Http::STATUS_BAD_REQUEST);
		}

		$this->logger->info('Starting sync', [
			'userId' => $userId,
			'direction' => $direction,
		]);

		$response = [
			'success' => true,
			'direction' => $direction,
		];

		try {
			// Sync CalDAV to Habitica
			if ($direction === 'both' || $direction === 'caldav-to-habitica') {
				$this->logger->info('Syncing CalDAV to Habitica', ['userId' => $userId]);
				$result = $this->habiticaService->syncCalDAVTasksToHabitica($userId);
				$response['caldav_to_habitica'] = [
					'created' => $result['created'],
					'failed' => $result['failed'],
					'skipped' => $result['skipped'],
					'results' => $result['results'],
				];
			}

			// Sync Habitica to CalDAV
			if ($direction === 'both' || $direction === 'habitica-to-caldav') {
				$this->logger->info('Syncing Habitica to CalDAV', ['userId' => $userId]);
				$result = $this->habiticaService->syncHabiticaTasksToCalDAV($userId);
				$response['habitica_to_caldav'] = [
					'created' => $result['created'],
					'updated' => $result['updated'],
					'failed' => $result['failed'],
					'skipped' => $result['skipped'],
					'results' => $result['results'],
				];
			}

			$this->logger->info('Sync completed', [
				'userId' => $userId,
				'direction' => $direction,
			]);

			return new DataResponse($response);
		} catch (\Exception $e) {
			$this->logger->error('Sync failed', [
				'userId' => $userId,
				'direction' => $direction,
				'error' => $e->getMessage(),
			]);

			return new DataResponse([
				'success' => false,
				'error' => $e->getMessage(),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
