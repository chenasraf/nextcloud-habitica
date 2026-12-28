<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Service\SpriteStore;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * Habitica avatar sprites, for drawing the character on the dashboard.
 *
 * @psalm-api
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
final class SpriteController extends Controller {
	/** Sprites never change once Habitica publishes them. */
	private const CACHE_SECONDS = 7 * 24 * 60 * 60;

	public function __construct(
		string $appName,
		IRequest $request,
		private SpriteStore $sprites,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @return DataDisplayResponse<Http::STATUS_OK, array{Content-Type: string}>|Response<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 600, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/sprites/{file}')]
	public function show(string $file): Response {
		try {
			$sprite = $this->sprites->get($file);
		} catch (\InvalidArgumentException) {
			return new Response(Http::STATUS_BAD_REQUEST);
		}
		if ($sprite === null) {
			return new Response(Http::STATUS_NOT_FOUND);
		}

		$response = new DataDisplayResponse($sprite['content'], Http::STATUS_OK, ['Content-Type' => $sprite['mime']]);
		$response->cacheFor(self::CACHE_SECONDS);
		return $response;
	}
}
