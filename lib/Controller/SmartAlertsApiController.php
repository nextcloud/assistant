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
use OCA\Assistant\Service\SmartAlertsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;

/**
 * @psalm-import-type AssistantSmartAlert from ResponseDefinitions
 */
class SmartAlertsApiController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $l10n,
		private SmartAlertsService $smartAlertsService,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the smart alerts of the current user
	 *
	 * @return DataResponse<Http::STATUS_OK, array{alerts: list<AssistantSmartAlert>}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: Alerts listed
	 * 401: User is not authenticated
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['smart_alerts'])]
	#[ApiRoute(verb: 'GET', url: '/api/v1/smart-alerts')]
	public function listAlerts(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		return new DataResponse(['alerts' => $this->smartAlertsService->listAlerts($this->userId)]);
	}

	/**
	 * Add a smart alert for the current user
	 *
	 * When a file in the folder is created or changed, the AI checks whether it matches the condition
	 * and the user gets a notification that quotes the passage that shows it.
	 *
	 * @param string $folderPath Path of one of the user's own folders, relative to their files
	 * @param string $condition What the user wants to be alerted about, in plain words
	 * @param list<string> $keywords Only files that contain one of these words, ignoring case, are checked by the AI. All files if empty
	 * @return DataResponse<Http::STATUS_CREATED, array{alert: AssistantSmartAlert}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 201: Alert added
	 * 400: Invalid folder, condition or keywords, or too many alerts
	 * 401: User is not authenticated
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['smart_alerts'])]
	#[ApiRoute(verb: 'POST', url: '/api/v1/smart-alerts')]
	public function createAlert(string $folderPath, string $condition, array $keywords = []): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$alert = $this->smartAlertsService->createAlert($this->userId, $folderPath, $condition, $keywords);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse(['alert' => $alert], Http::STATUS_CREATED);
	}

	/**
	 * Pause or resume a smart alert of the current user
	 *
	 * @param string $alertId ID of the alert
	 * @param bool $enabled Whether files are checked against the alert
	 * @return DataResponse<Http::STATUS_OK, array{alert: AssistantSmartAlert}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: Alert updated
	 * 401: User is not authenticated
	 * 404: Alert not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['smart_alerts'])]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/smart-alerts/{alertId}')]
	public function updateAlert(string $alertId, bool $enabled): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$alert = $this->smartAlertsService->setEnabled($this->userId, $alertId, $enabled);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(['alert' => $alert]);
	}

	/**
	 * Delete a smart alert of the current user
	 *
	 * @param string $alertId ID of the alert
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: Alert deleted
	 * 401: User is not authenticated
	 * 404: Alert not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['smart_alerts'])]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/smart-alerts/{alertId}')]
	public function deleteAlert(string $alertId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$this->smartAlertsService->deleteAlert($this->userId, $alertId);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse([]);
	}
}
