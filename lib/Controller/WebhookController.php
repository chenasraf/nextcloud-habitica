<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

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
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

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

		try {
			$this->runner->run($uid);
		} catch (\Exception $e) {
			// The failure is recorded for the user's dashboard; Habitica only needs to know the call
			// arrived, or it counts this server as failing.
			$this->logger->info('Sync after a Habitica webhook failed', ['uid' => $uid, 'exception' => $e]);
		}
		return new JSONResponse(['ok' => true]);
	}
}
