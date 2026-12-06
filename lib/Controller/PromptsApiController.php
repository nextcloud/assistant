<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\ResponseDefinitions;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\PromptLibraryService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;

/**
 * @psalm-import-type AssistantPrompt from ResponseDefinitions
 */
class PromptsApiController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $l10n,
		private PromptLibraryService $promptLibraryService,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the prompts the current user can insert in the chat
	 *
	 * @return DataResponse<Http::STATUS_OK, array{personal: list<AssistantPrompt>, organization: list<AssistantPrompt>, maxPrompts: int, maxTitleLength: int, maxTextLength: int}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: Prompts listed: the user's own ones and the ones provided by the administrators
	 * 401: User is not authenticated
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['prompts'])]
	public function listPrompts(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		return new DataResponse([
			'personal' => $this->promptLibraryService->listPrompts($this->userId),
			'organization' => $this->promptLibraryService->listPrompts(null),
			'maxPrompts' => PromptLibraryService::MAX_PROMPTS,
			'maxTitleLength' => PromptLibraryService::MAX_TITLE_LENGTH,
			'maxTextLength' => PromptLibraryService::MAX_TEXT_LENGTH,
		]);
	}

	/**
	 * Save a prompt for the current user
	 *
	 * @param string $title Title of the prompt, shown in the prompt menu
	 * @param string $text Text that is inserted into the chat input
	 * @return DataResponse<Http::STATUS_CREATED, array{prompt: AssistantPrompt}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 201: Prompt saved
	 * 400: Invalid prompt or too many prompts
	 * 401: User is not authenticated
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['prompts'])]
	public function createPrompt(string $title, string $text): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		return $this->create($this->userId, $title, $text);
	}

	/**
	 * Change a prompt of the current user
	 *
	 * @param string $promptId ID of the prompt
	 * @param string $title New title of the prompt
	 * @param string $text New text of the prompt
	 * @return DataResponse<Http::STATUS_OK, array{prompt: AssistantPrompt}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Prompt changed
	 * 400: Invalid prompt
	 * 401: User is not authenticated
	 * 404: Prompt not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['prompts'])]
	public function updatePrompt(string $promptId, string $title, string $text): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		return $this->update($this->userId, $promptId, $title, $text);
	}

	/**
	 * Remove a prompt of the current user
	 *
	 * @param string $promptId ID of the prompt
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Prompt removed
	 * 401: User is not authenticated
	 * 404: Prompt not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['prompts'])]
	public function deletePrompt(string $promptId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		return $this->delete($this->userId, $promptId);
	}

	/**
	 * Add a prompt that all users can insert in the chat
	 *
	 * @param string $title Title of the prompt, shown in the prompt menu
	 * @param string $text Text that is inserted into the chat input
	 * @return DataResponse<Http::STATUS_CREATED, array{prompt: AssistantPrompt}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{error: string}, array{}>
	 *
	 * 201: Prompt added
	 * 400: Invalid prompt or too many prompts
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION, tags: ['prompts'])]
	public function createOrganizationPrompt(string $title, string $text): DataResponse {
		return $this->create(null, $title, $text);
	}

	/**
	 * Change a prompt that all users can insert in the chat
	 *
	 * @param string $promptId ID of the prompt
	 * @param string $title New title of the prompt
	 * @param string $text New text of the prompt
	 * @return DataResponse<Http::STATUS_OK, array{prompt: AssistantPrompt}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Prompt changed
	 * 400: Invalid prompt
	 * 404: Prompt not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION, tags: ['prompts'])]
	public function updateOrganizationPrompt(string $promptId, string $title, string $text): DataResponse {
		return $this->update(null, $promptId, $title, $text);
	}

	/**
	 * Remove a prompt that all users can insert in the chat
	 *
	 * @param string $promptId ID of the prompt
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Prompt removed
	 * 404: Prompt not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION, tags: ['prompts'])]
	public function deleteOrganizationPrompt(string $promptId): DataResponse {
		return $this->delete(null, $promptId);
	}

	/**
	 * @return DataResponse<Http::STATUS_CREATED, array{prompt: AssistantPrompt}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{error: string}, array{}>
	 */
	private function create(?string $userId, string $title, string $text): DataResponse {
		try {
			$prompt = $this->promptLibraryService->createPrompt($userId, $title, $text);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse(['prompt' => $prompt], Http::STATUS_CREATED);
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, array{prompt: AssistantPrompt}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 */
	private function update(?string $userId, string $promptId, string $title, string $text): DataResponse {
		try {
			$prompt = $this->promptLibraryService->updatePrompt($userId, $promptId, $title, $text);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(['prompt' => $prompt]);
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 */
	private function delete(?string $userId, string $promptId): DataResponse {
		try {
			$this->promptLibraryService->deletePrompt($userId, $promptId);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse([]);
	}
}
