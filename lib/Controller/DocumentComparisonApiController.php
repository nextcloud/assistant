<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\DocumentComparisonService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class DocumentComparisonApiController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $l10n,
		private DocumentComparisonService $documentComparisonService,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Suggest aspects to compare documents by
	 *
	 * Schedule a text generation task whose output is a comma-separated list of aspects
	 *
	 * @param list<int> $fileIds The documents to compare
	 * @return DataResponse<Http::STATUS_OK, array{taskId: int}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: The task has been scheduled
	 * 400: The documents cannot be compared
	 * 401: Not logged in
	 */
	#[NoAdminRequired]
	public function suggestAspects(array $fileIds): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new DataResponse(['taskId' => $this->documentComparisonService->scheduleAspectSuggestion($this->userId, $fileIds)]);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to suggest aspects to compare documents by', ['exception' => $e]);
			return new DataResponse(['error' => $this->l10n->t('Failed to suggest aspects')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Compare documents
	 *
	 * Start the comparison in a new chat session. The result is posted as the answer of the session.
	 *
	 * @param list<int> $fileIds The documents to compare
	 * @param list<string> $aspects What to compare the documents by
	 * @return DataResponse<Http::STATUS_OK, array{sessionId: int}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: The comparison has been started
	 * 400: The documents or the aspects are invalid
	 * 401: Not logged in
	 */
	#[NoAdminRequired]
	public function compare(array $fileIds, array $aspects): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new DataResponse(['sessionId' => $this->documentComparisonService->startComparison($this->userId, $fileIds, $aspects)]);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to start a document comparison', ['exception' => $e]);
			return new DataResponse(['error' => $this->l10n->t('Failed to start the comparison')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
