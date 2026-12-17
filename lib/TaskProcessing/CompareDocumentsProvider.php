<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\TaskProcessing;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\DocumentComparisonService;
use OCP\Files\File;
use OCP\IL10N;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\ISynchronousProvider;

class CompareDocumentsProvider implements ISynchronousProvider {

	public function __construct(
		private IL10N $l,
		private DocumentComparisonService $documentComparisonService,
	) {
	}

	public function getId(): string {
		return Application::APP_ID . '-compare-documents';
	}

	public function getName(): string {
		return $this->l->t('Assistant');
	}

	public function getTaskTypeId(): string {
		return CompareDocumentsTaskType::ID;
	}

	public function getExpectedRuntime(): int {
		return 120;
	}

	public function getInputShapeEnumValues(): array {
		return [];
	}

	public function getInputShapeDefaults(): array {
		return [];
	}

	public function getOptionalInputShape(): array {
		return [];
	}

	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	public function getOutputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalOutputShape(): array {
		return [];
	}

	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	public function process(?string $userId, array $input, callable $reportProgress): array {
		$files = $input['files'] ?? null;
		$aspects = $input['aspects'] ?? null;
		if ($userId === null || !is_array($files) || !is_array($aspects)) {
			throw new ProcessingException('Invalid input');
		}
		$files = array_values(array_filter($files, static fn ($file) => $file instanceof File));
		$aspects = array_values(array_filter($aspects, 'is_string'));
		try {
			$output = $this->documentComparisonService->compare($userId, $files, $aspects, $reportProgress);
		} catch (BadRequestException $e) {
			throw new UserFacingProcessingException($e->getMessage(), userFacingMessage: $e->getMessage());
		}
		return ['output' => $output];
	}
}
