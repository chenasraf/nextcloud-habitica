<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Controller;

use OCA\Habitica\Habitica\HabiticaException;
use OCA\Habitica\Habitica\InvalidCredentialsException;
use OCA\Habitica\ResponseDefinitions;
use OCA\Habitica\Service\CharacterService;
use OCA\Habitica\Service\NotConnectedException;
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
 * @psalm-import-type HabiticaCharacter from ResponseDefinitions
 */
final class CharacterController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private CharacterService $characters,
		private IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the connected Habitica character: stats and the party's quest
	 *
	 * @return DataResponse<Http::STATUS_OK, HabiticaCharacter, array{}>
	 * @throws OCSBadRequestException No Habitica account is connected, or Habitica rejected its credentials
	 * @throws OCSException Habitica could not be reached
	 *
	 * 200: Character returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/character')]
	#[NoAdminRequired]
	public function show(): DataResponse {
		if ($this->userId === null) {
			throw new OCSException('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new DataResponse($this->characters->get($this->userId));
		} catch (NotConnectedException) {
			throw new OCSBadRequestException($this->l10n->t('Connect your Habitica account first.'));
		} catch (InvalidCredentialsException) {
			throw new OCSBadRequestException($this->l10n->t('Habitica no longer accepts your User ID and API Token. Please connect your account again.'));
		} catch (HabiticaException) {
			throw new OCSException($this->l10n->t('Habitica could not be reached. Please try again later.'), Http::STATUS_BAD_GATEWAY);
		}
	}
}
