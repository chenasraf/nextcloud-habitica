<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** @psalm-api */
final class ApiController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Receive a webhook event from Habitica
	 *
	 * @param mixed $data Webhook payload from Habitica
	 * @return DataResponse<Http::STATUS_OK, array{success: bool, message: string}, array{}>
	 *
	 * 200: Webhook received
	 */
	#[ApiRoute(verb: 'POST', url: '/api/webhook')]
	#[NoCSRFRequired]
	#[PublicPage]
	public function webhook(mixed $data = []): DataResponse {
		$this->logger->info('Habitica webhook received', [
			'data' => $data,
			'headers' => [
				'x-client-id' => $this->request->getHeader('x-client-id'),
				'x-webhook-id' => $this->request->getHeader('x-webhook-id'),
				'user-agent' => $this->request->getHeader('user-agent'),
			],
		]);

		return new DataResponse([
			'success' => true,
			'message' => 'Webhook received',
		]);
	}
}
