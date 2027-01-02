<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\Service\AiTransparencyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Usage overview of AI tasks for the admin settings. Admin only (no NoAdminRequired attribute).
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class AdminUsageController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private AiTransparencyService $aiTransparencyService,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the AI task usage of the last days
	 *
	 * @param int $days Period in days, 7 or 30
	 * @return DataResponse
	 */
	#[FrontpageRoute(verb: 'GET', url: '/admin/usage')]
	public function getUsage(int $days = 7): DataResponse {
		if (!in_array($days, AiTransparencyService::USAGE_PERIODS, true)) {
			return new DataResponse(['error' => 'Unsupported period'], Http::STATUS_BAD_REQUEST);
		}
		try {
			return new DataResponse($this->aiTransparencyService->getUsageStats($days));
		} catch (\Throwable $e) {
			$this->logger->error('Failed to get the AI task usage', ['exception' => $e]);
			return new DataResponse(['error' => 'Failed to get the AI task usage'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
