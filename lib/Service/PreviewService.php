<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OC\User\NoUserException;
use OCP\Files\File;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IPreview;
use Psr\Log\LoggerInterface;

class PreviewService {

	public function __construct(
		private IRootFolder $root,
		private LoggerInterface $logger,
		private IPreview $previewManager,
		private IMimeTypeDetector $mimeTypeDetector,
	) {
	}

	/**
	 * @param int $fileId
	 * @param string $userId
	 * @return File|null
	 * @throws NotPermittedException
	 * @throws NoUserException
	 */
	public function getUserFile(int $fileId, string $userId): ?File {
		return self::getReadableFile($this->root->getUserFolder($userId)->getById($fileId));
	}

	/**
	 * @param File $file
	 * @param int $x
	 * @param int $y
	 * @param string|null $fallbackMimeType
	 * @return array|null
	 */
	public function getFilePreviewFile(File $file, int $x = 100, int $y = 100, ?string $fallbackMimeType = null): ?array {
		$mimetype = $file->getMimeType();
		if ($mimetype === 'application/octet-stream' && $fallbackMimeType !== null) {
			$mimetype = $fallbackMimeType;
		};
		if ($this->previewManager->isMimeSupported($mimetype)) {
			try {
				return [
					'type' => 'file',
					'file' => $this->previewManager->getPreview($file, $x, $y, false, IPreview::MODE_FILL, $mimetype),
				];
			} catch (NotFoundException $e) {
				$this->logger->error('Mimetype is supported but no preview available', ['exception' => $e]);
			}
		}
		// fallback: mimetype icon
		return [
			'type' => 'icon',
			'icon' => $this->mimeTypeDetector->mimeTypeIcon($file->getMimeType()),
		];
	}

	/**
	 * @param int $fileId
	 * @param string $userId
	 * @param int $x
	 * @param int $y
	 * @return array|null
	 * @throws NoUserException
	 * @throws NotPermittedException
	 */
	public function getUserFilePreviewFile(int $fileId, string $userId, int $x = 100, int $y = 100): ?array {
		$file = $this->getUserFile($fileId, $userId);
		if ($file !== null) {
			if (!self::canSeeContent($file)) {
				return [
					'type' => 'icon',
					'icon' => $this->mimeTypeDetector->mimeTypeIcon($file->getMimeType()),
				];
			}
			return $this->getFilePreviewFile($file, $x, $y);
		}
		return null;
	}

	/**
	 * Same check as WebDAV and the core preview controller do: a share without download permission hides the content
	 */
	public static function canSeeContent(File $file): bool {
		$storage = $file->getStorage();
		if ($storage->instanceOfStorage(ISharedStorage::class)) {
			/** @var ISharedStorage $storage */
			return $storage->getShare()->canSeeContent();
		}
		return true;
	}

	/**
	 * A file the user reaches through several mounts is readable if one of them shows the content
	 *
	 * @param Node[] $nodes the nodes of one file ID
	 * @return File|null the first file whose content the user can see, else the first file
	 */
	public static function getReadableFile(array $nodes): ?File {
		$first = null;
		foreach ($nodes as $node) {
			if (!$node instanceof File) {
				continue;
			}
			if (self::canSeeContent($node)) {
				return $node;
			}
			$first ??= $node;
		}
		return $first;
	}
}
