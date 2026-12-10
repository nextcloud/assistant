<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\Db\ResearchJob;
use OCA\Assistant\Db\ResearchJobMapper;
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
use OCP\DB\Exception;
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
		private ResearchJobMapper $researchJobMapper,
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

	/**
	 * Estimate a research
	 *
	 * Tells the user what a research involves before it is started. The duration is based on how long the chat model
	 * took for earlier tasks on this server, or on what the chat provider expects.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{max_files: int, duration: ?int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR, '', array{}>
	 *
	 * 200: The number of files a research reads at most and its usual duration in seconds, null if unknown
	 * 403: User not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['research'])]
	#[ApiRoute(verb: 'GET', url: '/research/estimate')]
	public function getResearchEstimate(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse('', Http::STATUS_FORBIDDEN);
		}
		try {
			return new DataResponse($this->researchService->estimate());
		} catch (InternalException $e) {
			$this->logger->error('Error while estimating a research for user ' . $this->userId, ['exception' => $e]);
			return new DataResponse('', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Get the researches of a chat session
	 *
	 * @param int $sessionId The chat session
	 * @return DataResponse<Http::STATUS_OK, array{jobs: list<AssistantResearchJob>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR, '', array{}>
	 *
	 * 200: Researches returned, oldest first
	 * 403: User not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['research'])]
	#[ApiRoute(verb: 'GET', url: '/research')]
	public function getSessionResearch(int $sessionId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse('', Http::STATUS_FORBIDDEN);
		}
		try {
			$jobs = $this->researchJobMapper->findForSession($this->userId, $sessionId);
			return new DataResponse(['jobs' => array_map(static fn (ResearchJob $job) => $job->jsonSerialize(), $jobs)]);
		} catch (Exception $e) {
			$this->logger->error('Error while fetching the researches of user ' . $this->userId, ['exception' => $e]);
			return new DataResponse('', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Stop a research
	 *
	 * The research ends after its current step, without a report. Stopping a finished research changes nothing.
	 *
	 * @param int $id The research ID
	 * @return DataResponse<Http::STATUS_OK, array{job: AssistantResearchJob, message: ?AssistantChatMessage}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, '', array{}>
	 *
	 * 200: Research stopped, the message is the answer added to the chat session
	 * 403: User not logged in
	 * 404: Research not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['research'])]
	#[ApiRoute(verb: 'POST', url: '/research/{id}/stop')]
	public function stopResearch(int $id): DataResponse {
		try {
			['job' => $job, 'message' => $message] = $this->researchService->stop($this->userId, $id);
			return new DataResponse(['job' => $job->jsonSerialize(), 'message' => $message?->jsonSerialize()]);
		} catch (NotFoundException) {
			return new DataResponse('', Http::STATUS_NOT_FOUND);
		} catch (UnauthorizedException) {
			return new DataResponse('', Http::STATUS_FORBIDDEN);
		} catch (InternalException $e) {
			$this->logger->error('Error while stopping a research of user ' . $this->userId, ['exception' => $e]);
			return new DataResponse('', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
