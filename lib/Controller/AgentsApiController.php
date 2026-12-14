<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\Service\AgentsService;
use OCA\Assistant\Service\AgentStatusService;
use OCA\Assistant\Service\AgentUserException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * CRUD access to the agents of the "agent as a user" feature (admin only)
 */
class AgentsApiController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $l10n,
		private AgentsService $agentsService,
		private IUserManager $userManager,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
	) {
		parent::__construct($appName, $request);
	}

	private function checkAdmin(): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		return $this->groupManager->isInGroup($user->getUID(), 'admin');
	}

	/**
	 * @param list<string> $accessUsers
	 * @param list<string> $accessGroups
	 * @return string|null A localized error message, or null when all entries are valid
	 */
	private function validateAccessLists(array $accessUsers, array $accessGroups): ?string {
		foreach ($accessUsers as $accessUserId) {
			if (!is_string($accessUserId) || $this->userManager->get($accessUserId) === null) {
				return $this->l10n->t('The user "%s" does not exist', [$accessUserId]);
			}
		}
		foreach ($accessGroups as $accessGroupId) {
			if (!is_string($accessGroupId) || $this->groupManager->get($accessGroupId) === null) {
				return $this->l10n->t('The group "%s" does not exist', [$accessGroupId]);
			}
		}
		return null;
	}

	/**
	 * List all agents (admin only)
	 *
	 * @return DataResponse<Http::STATUS_OK, array{agents: list<array{id: int, user_id: string, display_name: string, personality: ?string, scope: ?string, status: string, custom_status: ?string, restricted: bool, access_users: list<string>, access_groups: list<string>}>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{error: string}, array{}>
	 *
	 * 200: Agents returned
	 * 403: User is not an admin
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agents'])]
	public function listAgents(): DataResponse {
		if (!$this->checkAdmin()) {
			return new DataResponse(['error' => $this->l10n->t('Only administrators can manage agents')], Http::STATUS_FORBIDDEN);
		}
		return new DataResponse(['agents' => $this->agentsService->serializeAgents()]);
	}

	/**
	 * Create an agent (admin only)
	 *
	 * A dedicated Nextcloud user is created in the default database backend.
	 *
	 * @param string $name The name of the agent
	 * @param string $userId The user id of the agent's dedicated Nextcloud user, which must not exist yet
	 * @param string $personality The agent's system prompt
	 * @param string $scope Optional scope for later use
	 * @param list<string> $accessUsers User ids that may access the agent
	 * @param list<string> $accessGroups Group ids that may access the agent
	 * @param bool $restrictAccess When true, only the listed users and groups may access the agent
	 * @param string $status The user status message shown for the agent (empty = default status message)
	 * @return DataResponse<Http::STATUS_CREATED, array{agent: array{id: int, user_id: string, display_name: string, personality: ?string, scope: ?string, status: string, custom_status: ?string, restricted: bool, access_users: list<string>, access_groups: list<string>}}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{error: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{error: string}, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 201: Agent created
	 * 400: Invalid data, e.g. the user id is already taken
	 * 403: User is not an admin
	 * 500: Agent creation failed
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agents'])]
	public function createAgent(
		string $name = '', string $userId = '', string $personality = '', string $scope = '',
		array $accessUsers = [], array $accessGroups = [], bool $restrictAccess = false, string $status = '',
	): DataResponse {
		if (!$this->checkAdmin()) {
			return new DataResponse(['error' => $this->l10n->t('Only administrators can manage agents')], Http::STATUS_FORBIDDEN);
		}
		$name = trim($name);
		$userId = trim($userId);
		$status = trim($status);
		if ($name === '' || $userId === '') {
			return new DataResponse(['error' => $this->l10n->t('Name and user id are required')], Http::STATUS_BAD_REQUEST);
		}
		if (strlen($personality) > 64_000) {
			return new DataResponse(['error' => $this->l10n->t('The agent personality is too long')], Http::STATUS_BAD_REQUEST);
		}
		if (mb_strlen($status) > AgentStatusService::MAX_STATUS_MESSAGE_LENGTH) {
			return new DataResponse(['error' => $this->l10n->t('The agent status is too long')], Http::STATUS_BAD_REQUEST);
		}
		$validationError = $this->validateAccessLists($accessUsers, $accessGroups);
		if ($validationError !== null) {
			return new DataResponse(['error' => $validationError], Http::STATUS_BAD_REQUEST);
		}
		try {
			// an empty status means "use the default status message"
			$agent = $this->agentsService->createAgent(
				$name, $userId, $personality, $scope,
				$accessUsers, $accessGroups, $restrictAccess,
				$status !== '' ? $status : null,
			);
			return new DataResponse(['agent' => $this->agentsService->serializeAgent($agent)], Http::STATUS_CREATED);
		} catch (AgentUserException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $this->l10n->t('Failed to create the agent')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Update an agent (admin only)
	 *
	 * @param int $id The agent id
	 * @param string|null $personality The new personality (system prompt)
	 * @param string|null $scope The new scope
	 * @param list<string>|null $accessUsers When not null, replaces the user ids that may access the agent
	 * @param list<string>|null $accessGroups When not null, replaces the group ids that may access the agent
	 * @param bool|null $restrictAccess When not null, replaces whether only the listed users and groups may access the agent;
	 *                                  a restricted agent without any listed user or group cannot be used by anybody
	 * @param string|null $status When not null, replaces the user status message shown for the agent (empty = default status message)
	 * @return DataResponse<Http::STATUS_OK, array{agent: array{id: int, user_id: string, display_name: string, personality: ?string, scope: ?string, status: string, custom_status: ?string, restricted: bool, access_users: list<string>, access_groups: list<string>}}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{error: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{error: string}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Agent updated
	 * 400: Invalid data
	 * 403: User is not an admin
	 * 404: Agent not found
	 * 500: Agent update failed
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agents'])]
	public function updateAgent(
		int $id, ?string $personality = null, ?string $scope = null,
		?array $accessUsers = null, ?array $accessGroups = null, ?bool $restrictAccess = null, ?string $status = null,
	): DataResponse {
		if (!$this->checkAdmin()) {
			return new DataResponse(['error' => $this->l10n->t('Only administrators can manage agents')], Http::STATUS_FORBIDDEN);
		}
		$agent = $this->agentsService->getAgentById($id);
		if ($agent === null) {
			return new DataResponse(['error' => $this->l10n->t('Agent not found')], Http::STATUS_NOT_FOUND);
		}
		if ($status !== null && mb_strlen($status) > AgentStatusService::MAX_STATUS_MESSAGE_LENGTH) {
			return new DataResponse(['error' => $this->l10n->t('The agent status is too long')], Http::STATUS_BAD_REQUEST);
		}
		if ($accessUsers !== null || $accessGroups !== null) {
			$validationError = $this->validateAccessLists($accessUsers ?? [], $accessGroups ?? []);
			if ($validationError !== null) {
				return new DataResponse(['error' => $validationError], Http::STATUS_BAD_REQUEST);
			}
		}
		try {
			$agent = $this->agentsService->updateAgent($id, $personality, $scope, $accessUsers, $accessGroups, $restrictAccess, $status);
			return new DataResponse(['agent' => $this->agentsService->serializeAgent($agent)]);
		} catch (AgentUserException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $this->l10n->t('Failed to update the agent')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Delete an agent (admin only)
	 *
	 * @param int $id The agent id
	 * @param int $deleteUser Whether the related Nextcloud user should be deleted too
	 * @return DataResponse<Http::STATUS_OK, array{action: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{error: string}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Agent deleted
	 * 403: User is not an admin
	 * 404: Agent not found
	 * 500: Agent deletion failed
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agents'])]
	public function deleteAgent(int $id, int $deleteUser = 0): DataResponse {
		if (!$this->checkAdmin()) {
			return new DataResponse(['error' => $this->l10n->t('Only administrators can manage agents')], Http::STATUS_FORBIDDEN);
		}
		$agent = $this->agentsService->getAgentById($id);
		if ($agent === null) {
			return new DataResponse(['error' => $this->l10n->t('Agent not found')], Http::STATUS_NOT_FOUND);
		}
		try {
			$this->agentsService->deleteAgent($id, $deleteUser === 1);
			return new DataResponse(['action' => 'deleted']);
		} catch (\Throwable $e) {
			return new DataResponse(['error' => $this->l10n->t('Failed to delete the agent')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
