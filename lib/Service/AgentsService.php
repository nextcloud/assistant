<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\Db\Agent;
use OCA\Assistant\Db\AgentMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Management of the "agent as a user" entities for the admin settings
 */
class AgentsService {

	public const ACL_TYPE_USER = 'user';
	public const ACL_TYPE_GROUP = 'group';

	private const MAX_PERSONALITY_LENGTH = 64_000;
	private const MAX_SCOPE_LENGTH = 4_000;

	public function __construct(
		private AgentMapper $agentMapper,
		private AgentUserService $agentUserService,
		private AgentStatusService $agentStatusService,
		private ChatService $chatService,
		private SessionMapper $sessionMapper,
		private SessionSummaryService $sessionSummaryService,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private LoggerInterface $logger,
		private IL10N $l10n,
	) {
	}

	/**
	 * @return list<Agent>
	 * @throws Exception
	 */
	public function getAllAgents(): array {
		return $this->agentMapper->getAllAgents();
	}

	/**
	 * @param int $id
	 * @return Agent|null
	 */
	public function getAgentById(int $id): ?Agent {
		try {
			return $this->agentMapper->getById($id);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			return null;
		}
	}

	/**
	 * @param string $userId
	 * @return Agent|null
	 */
	public function getAgentByUserId(string $userId): ?Agent {
		try {
			return $this->agentMapper->getByUserId($userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			return null;
		}
	}

	/**
	 * @param string $name
	 * @param string $userId
	 * @param string $personality
	 * @param string $scope
	 * @param list<string> $accessUsers User ids that may access the agent
	 * @param list<string> $accessGroups Group ids that may access the agent
	 * @param bool $restrictAccess When true, only the listed users and groups may access the agent
	 * @param string|null $status When null, the default status message is applied to the agent user
	 * @return Agent
	 * @throws AgentUserException
	 * @throws Exception
	 * @throws \Throwable When storing the agent, its access control or its status failed, the agent user is deleted again
	 */
	public function createAgent(
		string $name, string $userId, string $personality, string $scope,
		array $accessUsers = [], array $accessGroups = [], bool $restrictAccess = false, ?string $status = null,
	): Agent {
		if ($status !== null && mb_strlen($status) > AgentStatusService::MAX_STATUS_MESSAGE_LENGTH) {
			throw new AgentUserException($this->l10n->t('The agent status is too long'));
		}
		// the same limit as on update: an agent created with a longer scope
		// could not be saved again from the edit form
		if (strlen($scope) > self::MAX_SCOPE_LENGTH) {
			throw new AgentUserException($this->l10n->t('The agent scope is too long'));
		}
		$agent = new Agent();
		$agent->setUserId(trim(mb_strtolower($userId)));
		$agent->setPersonality(trim($personality));
		$agent->setScope(trim($scope));
		// a non-empty access list restricts the agent by itself; an empty
		// one only does so when the access restriction was requested, in
		// which case nobody has access
		$restricted = $restrictAccess || $accessUsers !== [] || $accessGroups !== [];
		// store the flag with the inserted row: between the insert and the
		// ACL write, an excluded user must not pass the access check
		$agent->setRestricted($restricted ? 1 : 0);
		try {
			$this->agentUserService->createAgentUser($name, $userId);
		} catch (AgentUserException $e) {
			$this->logger->warning('Failed to provision the agent user', ['exception' => $e]);
			throw $e;
		}
		try {
			$agent = $this->agentMapper->insert($agent);
			if ($restricted) {
				$this->agentMapper->setAcl((int)$agent->getId(), $this->makeAclEntries($accessUsers, $accessGroups), true);
			}
			$this->agentStatusService->setAgentStatus(
				$agent->getUserId(),
				$status ?? $this->agentStatusService->getDefaultStatusMessage(),
			);
		} catch (\Throwable $e) {
			// compensate: do not leave a half-created agent (orphan NC user
			// account, or an agent row with partial access control) behind
			$this->rollbackAgentCreation($agent);
			throw $e;
		}
		return $agent;
	}

	/**
	 * Delete the agent row, its access control and the NC user account of a
	 * half-created agent.
	 */
	private function rollbackAgentCreation(Agent $agent): void {
		try {
			$this->agentMapper->deleteAgent($agent);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the agent row of a half-created agent', ['exception' => $e]);
		}
		try {
			$this->agentUserService->deleteAgentUser($agent->getUserId());
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the user account of a half-created agent', ['exception' => $e]);
		}
	}

	/**
	 * @param int $id
	 * @param string|null $personality
	 * @param string|null $scope
	 * @param list<string>|null $accessUsers When not null, replaces the list of user ids that may access the agent
	 * @param list<string>|null $accessGroups When not null, replaces the list of group ids that may access the agent
	 * @param bool|null $restrictAccess When not null, replaces whether only the listed users and groups may access the agent;
	 *                                  when null, it is derived from the resulting access list
	 * @param string|null $status When not null, replaces the user status message of the agent user
	 * @return Agent
	 * @throws AgentUserException when the agent does not exist anymore
	 * @throws Exception
	 */
	public function updateAgent(
		int $id, ?string $personality = null, ?string $scope = null,
		?array $accessUsers = null, ?array $accessGroups = null, ?bool $restrictAccess = null, ?string $status = null,
	): Agent {
		try {
			$agent = $this->agentMapper->getById($id);
		} catch (DoesNotExistException $e) {
			throw new AgentUserException($this->l10n->t('Agent not found'));
		}
		if ($status !== null && mb_strlen($status) > AgentStatusService::MAX_STATUS_MESSAGE_LENGTH) {
			throw new AgentUserException($this->l10n->t('The agent status is too long'));
		}
		if ($personality !== null) {
			if (strlen($personality) > self::MAX_PERSONALITY_LENGTH) {
				throw new AgentUserException($this->l10n->t('The agent personality is too long'));
			}
			$agent->setPersonality(trim($personality));
		}
		if ($scope !== null) {
			if (strlen($scope) > self::MAX_SCOPE_LENGTH) {
				throw new AgentUserException($this->l10n->t('The agent scope is too long'));
			}
			$agent->setScope(trim($scope));
		}
		$agent = $this->agentMapper->update($agent);
		if ($accessUsers !== null || $accessGroups !== null || $restrictAccess !== null) {
			$entries = $this->getAgentAccess($id);
			$accessUsers ??= $entries['users'];
			$accessGroups ??= $entries['groups'];
			// a non-empty access list restricts the agent by itself; when the
			// restriction flag is not provided (API callers without it), an
			// empty list means "every user", like before the flag existed
			$restricted = $restrictAccess ?? ($accessUsers !== [] || $accessGroups !== []);
			$this->agentMapper->setAcl($id, $this->makeAclEntries($accessUsers, $accessGroups), $restricted);
			// setAcl stores the flag in the database only: the returned agent
			// must reflect it, the controller serializes it right away
			$agent->setRestricted($restricted ? 1 : 0);
		}
		if ($status !== null) {
			// an empty status means "use the default status message", like on
			// creation: clearing the message would leave the agent user without
			// any status in Talk, while the admin list shows the default one
			$this->agentStatusService->setAgentStatus(
				$agent->getUserId(),
				trim($status) !== '' ? $status : $this->agentStatusService->getDefaultStatusMessage(),
			);
		}
		return $agent;
	}

	/**
	 * @param int $id
	 * @param bool $deleteUser Whether the related NC user should be deleted too
	 * @return void
	 * @throws Exception
	 */
	public function deleteAgent(int $id, bool $deleteUser = false): void {
		try {
			$agent = $this->agentMapper->getById($id);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return;
		}
		$this->agentMapper->deleteAgent($agent);
		$this->deleteAgentChatData($agent->getUserId());

		if ($deleteUser) {
			$user = $this->userManager->get($agent->getUserId());
			if ($user !== null) {
				$user->delete();
			}
		}
	}

	/**
	 * Delete the chat data of an agent user: its sessions, messages and the
	 * assignments ordered through it. Without the agent row, new messages
	 * never trigger the agent again, but the existing sessions would keep
	 * delivering run results in Talk and block the user id of a future agent.
	 *
	 * Best effort: a failure is logged, the agent deletion still succeeds.
	 *
	 * @param string $agentUserId
	 * @return void
	 */
	private function deleteAgentChatData(string $agentUserId): void {
		try {
			$sessionIds = [];
			foreach ($this->sessionMapper->getAllUserSessions($agentUserId) as $session) {
				$sessionIds[] = (int)$session->getId();
			}
			if ($sessionIds !== []) {
				$this->chatService->deleteSessions($agentUserId, $sessionIds);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the chat data of a deleted agent', [
				'agentUserId' => $agentUserId,
				'exception' => $e,
			]);
		}
		try {
			$this->sessionSummaryService->deleteSummaryJobsForUser($agentUserId);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the summary jobs of a deleted agent', [
				'agentUserId' => $agentUserId,
				'exception' => $e,
			]);
		}
	}

	/**
	 * Deletes the agent entity of the given user, if there is one.
	 * Called when an agent user is deleted outside of this app.
	 *
	 * @param string $userId
	 * @return void
	 * @throws Exception
	 */
	public function deleteAgentForUser(string $userId): void {
		try {
			$agent = $this->agentMapper->getByUserId($userId);
		} catch (DoesNotExistException $e) {
			// Not an agent user, nothing to clean up
			return;
		}
		$this->agentMapper->deleteAgent($agent);
	}

	/**
	 * Remove the ACL entries of all agents targeting the same user or group.
	 * Used when that user or group is deleted, so that entries cannot pile up
	 * for non-existing targets and a new account with the same id does not
	 * inherit the access.
	 *
	 * @param string $type The ACL entry type, ACL_TYPE_USER or ACL_TYPE_GROUP
	 * @param string $target The user id or group id
	 * @return void
	 * @throws Exception
	 */
	public function deleteAgentAclEntries(string $type, string $target): void {
		$this->agentMapper->deleteAclEntries($type, $target);
	}

	/**
	 * The user ids and group ids that may access the agent.
	 * Both lists are empty when the access is not restricted.
	 *
	 * @param int $agentId
	 * @return array{users: list<string>, groups: list<string>}
	 * @throws Exception
	 */
	public function getAgentAccess(int $agentId): array {
		$users = [];
		$groups = [];
		foreach ($this->agentMapper->getAcl($agentId) as $entry) {
			if ($entry['type'] === self::ACL_TYPE_USER) {
				$users[] = $entry['target'];
			} elseif ($entry['type'] === self::ACL_TYPE_GROUP) {
				$groups[] = $entry['target'];
			}
		}
		return ['users' => $users, 'groups' => $groups];
	}

	/**
	 * The representation of an agent sent to the admin settings and the agents API
	 *
	 * @return array{id: int, user_id: string, display_name: string, personality: ?string, scope: ?string, status: string, custom_status: ?string, restricted: bool, access_users: list<string>, access_groups: list<string>}
	 * @throws Exception
	 */
	public function serializeAgent(Agent $agent): array {
		$user = $this->userManager->get($agent->getUserId());
		$access = $this->getAgentAccess((int)$agent->getId());
		return [
			'id' => (int)$agent->getId(),
			'user_id' => $agent->getUserId(),
			'display_name' => $user?->getDisplayName() ?: $agent->getUserId(),
			'personality' => $agent->getPersonality(),
			'scope' => $agent->getScope(),
			'status' => $this->agentStatusService->getStatus($agent->getUserId()),
			'custom_status' => $this->agentStatusService->getCustomMessage($agent->getUserId()),
			'restricted' => (bool)$agent->getRestricted(),
			'access_users' => $access['users'],
			'access_groups' => $access['groups'],
		];
	}

	/**
	 * @return list<array{id: int, user_id: string, display_name: string, personality: ?string, scope: ?string, status: string, custom_status: ?string, restricted: bool, access_users: list<string>, access_groups: list<string>}>
	 * @throws Exception
	 */
	public function serializeAgents(): array {
		$result = [];
		foreach ($this->getAllAgents() as $agent) {
			$result[] = $this->serializeAgent($agent);
		}
		return $result;
	}

	/**
	 * Lock the row of an agent, so that concurrent get-or-create of its
	 * sessions serialize, see AgentMapper::lockAgentRow
	 *
	 * @param string $agentUserId
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function lockAgentRow(string $agentUserId): void {
		$this->agentMapper->lockAgentRow($agentUserId);
	}

	/**
	 * Whether the user may access the agent:
	 * an empty access list means every user has access, unless the agent is
	 * restricted, in which case nobody has access,
	 * otherwise the user must be listed by id or belong to a listed group.
	 *
	 * @param Agent $agent
	 * @param IUser $user
	 * @return bool
	 * @throws Exception
	 */
	public function canUserAccessAgent(Agent $agent, IUser $user): bool {
		return $this->agentMapper->canUserAccess(
			(int)$agent->getId(),
			$user->getUID(),
			$this->groupManager->getUserGroupIds($user),
		);
	}

	/**
	 * Whether the human requester of an agent session still has the access to the agent:
	 * the ACL is re-checked on every interaction, the requester may have been
	 * removed from the agent access list since the session was created.
	 */
	public function canRequesterAccessAgent(Session $session, string $humanUserId): bool {
		$agent = $this->getAgentByUserId($session->getUserId());
		if ($agent === null) {
			return false;
		}
		$humanUser = $this->userManager->get($humanUserId);
		return $humanUser !== null && $this->canUserAccessAgent($agent, $humanUser);
	}

	/**
	 * @param list<string> $accessUsers
	 * @param list<string> $accessGroups
	 * @return list<array{type: string, target: string}>
	 */
	private function makeAclEntries(array $accessUsers, array $accessGroups): array {
		$entries = [];
		foreach ($accessUsers as $userId) {
			$entries[] = ['type' => self::ACL_TYPE_USER, 'target' => $userId];
		}
		foreach ($accessGroups as $groupId) {
			$entries[] = ['type' => self::ACL_TYPE_GROUP, 'target' => $groupId];
		}
		return $entries;
	}
}
