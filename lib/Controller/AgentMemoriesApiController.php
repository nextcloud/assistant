<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use InvalidArgumentException;
use OC\User\NoUserException;
use OCA\Assistant\Service\AgentMemoriesService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @psalm-import-type AssistantMemoryFolderPage from \OCA\Assistant\ResponseDefinitions
 */
class AgentMemoriesApiController extends OCSController {

	private const MAX_LIMIT = 100;

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $l10n,
		private AgentMemoriesService $agentMemoriesService,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List one level of the current user's memories folder
	 *
	 * Subfolders come first, then the memory files, each newest first.
	 *
	 * @param string $path Folder path relative to the memories folder, empty for the memories folder itself
	 * @param int<0, max> $offset Number of entries to skip
	 * @param int<1, 100> $limit Maximum number of entries to return
	 * @return DataResponse<Http::STATUS_OK, AssistantMemoryFolderPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Memories listed successfully
	 * 400: Invalid path, offset or limit
	 * 401: User is not authenticated
	 * 404: Memory folder not found
	 * 500: Memories could not be listed
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agent_memories'])]
	public function listMemoryFolder(string $path = '', int $offset = 0, int $limit = AgentMemoriesService::PAGE_SIZE): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		if ($offset < 0 || $limit < 1 || $limit > self::MAX_LIMIT) {
			return new DataResponse(['error' => $this->l10n->t('Invalid offset or limit')], Http::STATUS_BAD_REQUEST);
		}
		try {
			return new DataResponse($this->agentMemoriesService->listMemoryFolder($this->userId, $path, $offset, $limit));
		} catch (InvalidArgumentException $e) {
			return new DataResponse(['error' => $this->l10n->t('Invalid memory folder path')], Http::STATUS_BAD_REQUEST);
		} catch (NoUserException $e) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $this->l10n->t('Memory folder not found')], Http::STATUS_NOT_FOUND);
		} catch (Throwable $e) {
			$this->logger->error('Failed to list the agent memories', ['exception' => $e]);
			return new DataResponse(['error' => $this->l10n->t('Failed to list the memories')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
