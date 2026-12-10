<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\ResponseDefinitions;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\ResearchService;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type AssistantResearchJob from ResponseDefinitions
 * @psalm-import-type AssistantChatMessage from ResponseDefinitions
 */
class ResearchApiController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private ResearchService $researchService,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Start a research
	 *
	 * Adds the request to the chat session and researches it in the user's files in the background.
	 * The report is saved to the user's Assistant folder and linked in the chat session when it is ready.
	 *
	 * @param int $sessionId The chat session to add the request and the result to
	 * @param string $prompt What to research
	 * @return DataResponse<Http::STATUS_OK, array{job: AssistantResearchJob, messages: list<AssistantChatMessage>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR, '', array{}>
	 *
	 * 200: Research started
	 * 400: Empty request, no chat provider or too many researches running
	 * 403: User not logged in
	 * 404: Chat session not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['research'])]
	#[ApiRoute(verb: 'POST', url: '/research')]
	public function startResearch(int $sessionId, string $prompt): DataResponse {
		try {
			['job' => $job, 'messages' => $messages] = $this->researchService->start($this->userId, $sessionId, $prompt);
			return new DataResponse([
				'job' => $job->jsonSerialize(),
				'messages' => array_map(static fn ($message) => $message->jsonSerialize(), $messages),
			]);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (UnauthorizedException) {
			return new DataResponse('', Http::STATUS_FORBIDDEN);
		} catch (InternalException $e) {
			$this->logger->error('Error while starting a research for user ' . $this->userId, ['exception' => $e]);
			return new DataResponse('', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
