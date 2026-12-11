<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\BackgroundJob;

use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\DocumentTranslationService;
use OCA\Assistant\Service\NotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

class TranslateDocumentJob extends QueuedJob {

	public function __construct(
		ITimeFactory $timeFactory,
		private DocumentTranslationService $documentTranslationService,
		private NotificationService $notificationService,
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
		parent::__construct($timeFactory);
	}

	/**
	 * @param array{userId: string, fileId: int, targetLanguage: string} $argument
	 */
	protected function run($argument): void {
		['userId' => $userId, 'fileId' => $fileId, 'targetLanguage' => $targetLanguage] = $argument;
		try {
			$sourceFile = $this->documentTranslationService->getSourceFile($userId, $fileId);
		} catch (BadRequestException $e) {
			$this->logger->info('The document to translate is not available anymore', ['fileId' => $fileId, 'exception' => $e]);
			return;
		}

		$userFolder = $this->rootFolder->getUserFolder($userId);
		$sourcePath = $userFolder->getRelativePath($sourceFile->getPath()) ?? $sourceFile->getName();
		try {
			$targetFile = $this->documentTranslationService->translateDocument($userId, $sourceFile, $targetLanguage);
			$this->notificationService->sendDocumentTranslationNotification(
				$userId, $fileId, $sourceFile->getName(), $sourcePath,
				$targetFile->getId(), $targetFile->getName(), $userFolder->getRelativePath($targetFile->getPath()) ?? $targetFile->getName(),
			);
		} catch (\Throwable $e) {
			$this->logger->warning('Document translation failed', ['fileId' => $fileId, 'exception' => $e]);
			$this->notificationService->sendDocumentTranslationNotification($userId, $fileId, $sourceFile->getName(), $sourcePath);
		}
	}
}
