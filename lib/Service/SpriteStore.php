<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\AppInfo\Application;
use OCA\Habitica\Habitica\Avatar;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Habitica's avatar sprites, served from this server so browsers never contact Habitica's image
 * host. Each sprite is downloaded once and kept in the app's storage; sprites never change.
 */
class SpriteStore {
	public const ASSET_URL = 'https://habitica-assets.s3.amazonaws.com/mobileApp/images/';
	/** A sprite Habitica doesn't have is not asked for again until this has passed. */
	public const MISSING_SECONDS = 24 * 60 * 60;
	/** The largest sprites, animated backgrounds, are well under this. */
	private const MAX_BYTES = 2 * 1024 * 1024;
	private const FOLDER = 'sprites';

	private ICache $cache;

	public function __construct(
		private IAppData $appData,
		private IClientService $clientService,
		ICacheFactory $cacheFactory,
		private LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed(Application::APP_ID . '-sprites');
	}

	/**
	 * @return array{content: string, mime: string}|null The sprite, or null when Habitica has none by that name
	 * @throws \InvalidArgumentException The name is not a sprite file name
	 */
	public function get(string $file): ?array {
		if (!Avatar::isSpriteFile($file)) {
			throw new \InvalidArgumentException('Not a sprite file name');
		}

		$folder = $this->folder();
		if ($folder->fileExists($file)) {
			return ['content' => $folder->getFile($file)->getContent(), 'mime' => self::mime($file)];
		}
		if ($this->cache->get('missing-' . $file) !== null) {
			return null;
		}

		$content = $this->download($file);
		if ($content === null) {
			return null;
		}
		$folder->newFile($file, $content);
		return ['content' => $content, 'mime' => self::mime($file)];
	}

	private function download(string $file): ?string {
		try {
			$response = $this->clientService->newClient()->get(self::ASSET_URL . $file, ['timeout' => 20, 'http_errors' => false]);
		} catch (\Exception $e) {
			$this->logger->warning('Could not download a Habitica sprite', ['sprite' => $file, 'exception' => $e]);
			return null;
		}

		$status = $response->getStatusCode();
		$body = $response->getBody();
		$content = is_string($body) ? $body : '';
		// The asset host answers 403 rather than 404 for an image it does not have.
		if ($status === 403 || $status === 404) {
			$this->cache->set('missing-' . $file, true, self::MISSING_SECONDS);
			return null;
		}
		if ($status !== 200 || strlen($content) > self::MAX_BYTES || !self::isImage($file, $content)) {
			$this->logger->warning('Habitica sent an unexpected answer for a sprite', ['sprite' => $file, 'status' => $status]);
			return null;
		}
		return $content;
	}

	private function folder(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::FOLDER);
		}
	}

	private static function isImage(string $file, string $content): bool {
		return str_ends_with($file, '.gif')
			? str_starts_with($content, 'GIF8')
			: str_starts_with($content, "\x89PNG\r\n\x1a\n");
	}

	private static function mime(string $file): string {
		return str_ends_with($file, '.gif') ? 'image/gif' : 'image/png';
	}
}
