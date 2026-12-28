<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Db\Delivery;
use OCA\Habitica\Db\DeliveryMapper;
use OCA\Habitica\Service\WebhookService;
use OCA\Habitica\Sync\SyncRunner;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Receives Habitica's webhook calls. Habitica can't send the headers an OCS route requires, so this
 * is a plain route; the secret token in the URL says whose account changed.
 *
 * @psalm-api
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
final class WebhookController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private WebhookService $webhooks,
		private SyncRunner $runner,
		private DeliveryMapper $deliveries,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @return JSONResponse<Http::STATUS_OK|Http::STATUS_NOT_FOUND, array{ok: bool}, array{}>
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'habitica_webhook')]
	#[AnonRateLimit(limit: 120, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/webhook/{token}')]
	public function receive(string $token): JSONResponse {
		$uid = $this->webhooks->userForToken($token);
		if ($uid === null) {
			$response = new JSONResponse(['ok' => false], Http::STATUS_NOT_FOUND);
			$response->throttle();
			return $response;
		}

		$delivery = new Delivery();
		$delivery->setUserId($uid);
		$delivery->setReceivedAt($this->timeFactory->getTime());
		$started = hrtime(true);
		try {
			$result = $this->runner->run($uid);
			$delivery->setOutcome($result->ran ? Delivery::SYNCED : Delivery::BUSY);
			$delivery->setError($result->errors !== [] ? mb_substr($result->errors[0], 0, 255) : null);
		} catch (\Exception $e) {
			// The failure is recorded for the user's Sync page; Habitica only needs to know the call
			// arrived, or it counts this server as failing.
			$this->logger->info('Sync after a Habitica webhook failed', ['uid' => $uid, 'exception' => $e]);
			$delivery->setOutcome(Delivery::FAILED);
			$delivery->setError(mb_substr($e->getMessage(), 0, 255));
		}
		$delivery->setDurationMs(intdiv(hrtime(true) - $started, 1_000_000));
		try {
			$this->deliveries->record($delivery);
		} catch (\Exception $e) {
			$this->logger->warning('Could not record a Habitica webhook delivery', ['uid' => $uid, 'exception' => $e]);
		}
		return new JSONResponse(['ok' => true]);
	}
}
