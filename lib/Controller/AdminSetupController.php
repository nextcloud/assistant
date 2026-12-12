<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\SetupOverviewService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\TaskProcessing\Exception\PreConditionNotMetException;
use OCP\TaskProcessing\Exception\UnauthorizedException;
use OCP\TaskProcessing\Exception\ValidationException;
use Psr\Log\LoggerInterface;

/**
 * Feature tests of the setup overview in the admin settings. Admin only (no NoAdminRequired attribute).
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class AdminSetupController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private SetupOverviewService $setupOverviewService,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Start a test of a feature: schedule a small real task of its task type
	 *
	 * @param string $taskTypeId Task type of the feature
	 * @return DataResponse
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/setup/tests')]
	public function startTest(string $taskTypeId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$taskId = $this->setupOverviewService->startTest($taskTypeId, $this->userId);
			return new DataResponse(['taskId' => $taskId]);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (PreConditionNotMetException|ValidationException|UnauthorizedException $e) {
			// the admin needs to see why the provider does not accept the task
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to start the setup test of task type ' . $taskTypeId, ['exception' => $e]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Get the state of a feature test. A finished test is deleted after this call.
	 *
	 * @param int $taskId ID of the test task
	 * @return DataResponse
	 */
	#[FrontpageRoute(verb: 'GET', url: '/admin/setup/tests/{taskId}')]
	public function getTestResult(int $taskId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new DataResponse($this->setupOverviewService->getTestResult($taskId, $this->userId));
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Cancel and delete a feature test
	 *
	 * @param int $taskId ID of the test task
	 * @return DataResponse
	 */
	#[FrontpageRoute(verb: 'DELETE', url: '/admin/setup/tests/{taskId}')]
	public function cancelTest(int $taskId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$this->setupOverviewService->cancelTest($taskId, $this->userId);
			return new DataResponse([]);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
	}
}
