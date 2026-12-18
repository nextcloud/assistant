<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Db\TeamAgent;
use OCA\Assistant\Db\TeamAgentMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Management of the "team agent as a user" entities for the admin settings
 */
class TeamAgentsService {

	public const ACL_TYPE_USER = 'user';
	public const ACL_TYPE_GROUP = 'group';

	private const MAX_PERSONALITY_LENGTH = 64_000;

	public function __construct(
		private TeamAgentMapper $teamAgentMapper,
		private TeamAgentUserService $teamAgentUserService,
		private TeamAgentStatusService $teamAgentStatusService,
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
	 * @return list<TeamAgent>
	 * @throws Exception
	 */
	public function getAllTeamAgents(): array {
		return $this->teamAgentMapper->getAllTeamAgents();
	}

	/**
	 * @param int $id
	 * @return TeamAgent|null
	 */
	public function getTeamAgentById(int $id): ?TeamAgent {
		try {
			return $this->teamAgentMapper->getById($id);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			return null;
		}
	}

	/**
	 * @param string $userId
	 * @return TeamAgent|null
	 */
	public function getTeamAgentByUserId(string $userId): ?TeamAgent {
		try {
			return $this->teamAgentMapper->getByUserId($userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			return null;
		}
	}

	/**
	 * @param string $name
	 * @param string $userId
	 * @param string $personality
	 * @param list<string> $accessUsers User ids that may access the team agent
	 * @param list<string> $accessGroups Group ids that may access the team agent
	 * @param bool $restrictAccess When true, only the listed users and groups may access the team agent
	 * @param string|null $status When null, the default status message is applied to the team agent user
	 * @return TeamAgent
	 * @throws TeamAgentUserException
	 * @throws Exception
	 * @throws \Throwable When storing the team agent, its access control or its status failed, the team agent user is deleted again
	 */
	public function createTeamAgent(
		string $name, string $userId, string $personality,
		array $accessUsers = [], array $accessGroups = [], bool $restrictAccess = false, ?string $status = null,
	): TeamAgent {
		if ($status !== null && mb_strlen($status) > TeamAgentStatusService::MAX_STATUS_MESSAGE_LENGTH) {
			throw new TeamAgentUserException($this->l10n->t('The team agent status is too long'));
		}
		$teamAgent = new TeamAgent();
		$teamAgent->setUserId(trim(mb_strtolower($userId)));
		$teamAgent->setPersonality(trim($personality));
		// a non-empty access list restricts the team agent by itself; an empty
		// one only does so when the access restriction was requested, in
		// which case nobody has access
		$restricted = $restrictAccess || $accessUsers !== [] || $accessGroups !== [];
		// store the flag with the inserted row: between the insert and the
		// ACL write, an excluded user must not pass the access check
		$teamAgent->setRestricted($restricted ? 1 : 0);
		try {
			$this->teamAgentUserService->createTeamAgentUser($name, $userId);
		} catch (TeamAgentUserException $e) {
			$this->logger->warning('Failed to provision the team agent user', ['exception' => $e]);
			throw $e;
		}
		try {
			$teamAgent = $this->teamAgentMapper->insert($teamAgent);
			if ($restricted) {
				$this->teamAgentMapper->setAcl((int)$teamAgent->getId(), $this->makeAclEntries($accessUsers, $accessGroups), true);
			}
			$this->teamAgentStatusService->setTeamAgentStatus(
				$teamAgent->getUserId(),
				$status ?? $this->teamAgentStatusService->getDefaultStatusMessage(),
			);
		} catch (\Throwable $e) {
			// compensate: do not leave a half-created team agent (orphan NC user
			// account, or a team agent row with partial access control) behind
			$this->rollbackTeamAgentCreation($teamAgent);
			throw $e;
		}
		return $teamAgent;
	}

	/**
	 * Delete the team agent row, its access control and the NC user account of a
	 * half-created team agent.
	 */
	private function rollbackTeamAgentCreation(TeamAgent $teamAgent): void {
		try {
			$this->teamAgentMapper->deleteTeamAgent($teamAgent);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the team agent row of a half-created team agent', ['exception' => $e]);
		}
		try {
			$this->teamAgentUserService->deleteTeamAgentUser($teamAgent->getUserId());
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the user account of a half-created team agent', ['exception' => $e]);
		}
	}

	/**
	 * @param int $id
	 * @param string|null $personality
	 * @param list<string>|null $accessUsers When not null, replaces the list of user ids that may access the team agent
	 * @param list<string>|null $accessGroups When not null, replaces the list of group ids that may access the team agent
	 * @param bool|null $restrictAccess When not null, replaces whether only the listed users and groups may access the team agent;
	 *                                  when null, it is derived from the resulting access list
	 * @param string|null $status When not null, replaces the user status message of the team agent user
	 * @return TeamAgent
	 * @throws TeamAgentUserException when the team agent does not exist anymore
	 * @throws Exception
	 */
	public function updateTeamAgent(
		int $id, ?string $personality = null,
		?array $accessUsers = null, ?array $accessGroups = null, ?bool $restrictAccess = null, ?string $status = null,
	): TeamAgent {
		try {
			$teamAgent = $this->teamAgentMapper->getById($id);
		} catch (DoesNotExistException $e) {
			throw new TeamAgentUserException($this->l10n->t('TeamAgent not found'));
		}
		if ($status !== null && mb_strlen($status) > TeamAgentStatusService::MAX_STATUS_MESSAGE_LENGTH) {
			throw new TeamAgentUserException($this->l10n->t('The team agent status is too long'));
		}
		if ($personality !== null) {
			if (strlen($personality) > self::MAX_PERSONALITY_LENGTH) {
				throw new TeamAgentUserException($this->l10n->t('The team agent personality is too long'));
			}
			$teamAgent->setPersonality(trim($personality));
		}
		$teamAgent = $this->teamAgentMapper->update($teamAgent);
		if ($accessUsers !== null || $accessGroups !== null || $restrictAccess !== null) {
			$entries = $this->getTeamAgentAccess($id);
			$accessUsers ??= $entries['users'];
			$accessGroups ??= $entries['groups'];
			// a non-empty access list restricts the team agent by itself; when the
			// restriction flag is not provided (API callers without it), an
			// empty list means "every user", like before the flag existed
			$restricted = $restrictAccess ?? ($accessUsers !== [] || $accessGroups !== []);
			$this->teamAgentMapper->setAcl($id, $this->makeAclEntries($accessUsers, $accessGroups), $restricted);
			// setAcl stores the flag in the database only: the returned team agent
			// must reflect it, the controller serializes it right away
			$teamAgent->setRestricted($restricted ? 1 : 0);
		}
		if ($status !== null) {
			// an empty status means "use the default status message", like on
			// creation: clearing the message would leave the team agent user without
			// any status in Talk, while the admin list shows the default one
			$this->teamAgentStatusService->setTeamAgentStatus(
				$teamAgent->getUserId(),
				trim($status) !== '' ? $status : $this->teamAgentStatusService->getDefaultStatusMessage(),
			);
		}
		return $teamAgent;
	}

	/**
	 * @param int $id
	 * @param bool $deleteUser Whether the related NC user should be deleted too
	 * @return void
	 * @throws Exception
	 */
	public function deleteTeamAgent(int $id, bool $deleteUser = false): void {
		try {
			$teamAgent = $this->teamAgentMapper->getById($id);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return;
		}
		$this->teamAgentMapper->deleteTeamAgent($teamAgent);
		$this->deleteTeamAgentChatData($teamAgent->getUserId());

		if ($deleteUser) {
			$user = $this->userManager->get($teamAgent->getUserId());
			if ($user !== null) {
				$user->delete();
			}
		}
	}

	/**
	 * Delete the chat data of a team agent user: its sessions, messages and the
	 * assignments ordered through it. Without the team agent row, new messages
	 * never trigger the team agent again, but the existing sessions would keep
	 * delivering run results in Talk and block the user id of a future team agent.
	 *
	 * Best effort: a failure is logged, the team agent deletion still succeeds.
	 *
	 * @param string $agentUserId
	 * @return void
	 */
	private function deleteTeamAgentChatData(string $teamAgentUserId): void {
		try {
			$sessionIds = [];
			foreach ($this->sessionMapper->getAllUserSessions($teamAgentUserId) as $session) {
				$sessionIds[] = (int)$session->getId();
			}
			if ($sessionIds !== []) {
				$this->chatService->deleteSessions($teamAgentUserId, $sessionIds);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the chat data of a deleted team agent', [
				'teamAgentUserId' => $teamAgentUserId,
				'exception' => $e,
			]);
		}
		try {
			$this->sessionSummaryService->deleteSummaryJobsForUser($teamAgentUserId);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the summary jobs of a deleted team agent', [
				'teamAgentUserId' => $teamAgentUserId,
				'exception' => $e,
			]);
		}
	}

	/**
	 * Deletes the team agent entity of the given user, if there is one.
	 * Called when a team agent user is deleted outside of this app.
	 *
	 * @param string $userId
	 * @return void
	 * @throws Exception
	 */
	public function deleteTeamAgentForUser(string $userId): void {
		try {
			$teamAgent = $this->teamAgentMapper->getByUserId($userId);
		} catch (DoesNotExistException $e) {
			// Not a team agent user, nothing to clean up
			return;
		}
		$this->teamAgentMapper->deleteTeamAgent($teamAgent);
	}

	/**
	 * Remove the ACL entries of all team agents targeting the same user or group.
	 * Used when that user or group is deleted, so that entries cannot pile up
	 * for non-existing targets and a new account with the same id does not
	 * inherit the access.
	 *
	 * @param string $type The ACL entry type, ACL_TYPE_USER or ACL_TYPE_GROUP
	 * @param string $target The user id or group id
	 * @return void
	 * @throws Exception
	 */
	public function deleteTeamAgentAclEntries(string $type, string $target): void {
		$this->teamAgentMapper->deleteAclEntries($type, $target);
	}

	/**
	 * The user ids and group ids that may access the team agent.
	 * Both lists are empty when the access is not restricted.
	 *
	 * @param int $agentId
	 * @return array{users: list<string>, groups: list<string>}
	 * @throws Exception
	 */
	public function getTeamAgentAccess(int $teamAgentId): array {
		$users = [];
		$groups = [];
		foreach ($this->teamAgentMapper->getAcl($teamAgentId) as $entry) {
			if ($entry['type'] === self::ACL_TYPE_USER) {
				$users[] = $entry['target'];
			} elseif ($entry['type'] === self::ACL_TYPE_GROUP) {
				$groups[] = $entry['target'];
			}
		}
		return ['users' => $users, 'groups' => $groups];
	}

	/**
	 * The representation of a team agent sent to the admin settings and the team agents API
	 *
	 * @return array{id: int, user_id: string, display_name: string, personality: ?string, status: string, custom_status: ?string, restricted: bool, access_users: list<string>, access_groups: list<string>}
	 * @throws Exception
	 */
	public function serializeTeamAgent(TeamAgent $teamAgent): array {
		$user = $this->userManager->get($teamAgent->getUserId());
		$access = $this->getTeamAgentAccess((int)$teamAgent->getId());
		return [
			'id' => (int)$teamAgent->getId(),
			'user_id' => $teamAgent->getUserId(),
			'display_name' => $user?->getDisplayName() ?: $teamAgent->getUserId(),
			'personality' => $teamAgent->getPersonality(),
			'status' => $this->teamAgentStatusService->getStatus($teamAgent->getUserId()),
			'custom_status' => $this->teamAgentStatusService->getCustomMessage($teamAgent->getUserId()),
			'restricted' => (bool)$teamAgent->getRestricted(),
			'access_users' => $access['users'],
			'access_groups' => $access['groups'],
		];
	}

	/**
	 * @return list<array{id: int, user_id: string, display_name: string, personality: ?string, status: string, custom_status: ?string, restricted: bool, access_users: list<string>, access_groups: list<string>}>
	 * @throws Exception
	 */
	public function serializeTeamAgents(): array {
		$result = [];
		foreach ($this->getAllTeamAgents() as $teamAgent) {
			$result[] = $this->serializeTeamAgent($teamAgent);
		}
		return $result;
	}

	/**
	 * Lock the row of a team agent, so that concurrent get-or-create of its
	 * sessions serialize, see AgentMapper::lockAgentRow
	 *
	 * @param string $agentUserId
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function lockTeamAgentRow(string $teamAgentUserId): void {
		$this->teamAgentMapper->lockTeamAgentRow($teamAgentUserId);
	}

	/**
	 * Whether the user may access the team agent:
	 * an empty access list means every user has access, unless the team agent is
	 * restricted, in which case nobody has access,
	 * otherwise the user must be listed by id or belong to a listed group.
	 *
	 * @param TeamAgent $teamAgent
	 * @param IUser $user
	 * @return bool
	 * @throws Exception
	 */
	public function canUserAccessTeamAgent(TeamAgent $teamAgent, IUser $user): bool {
		return $this->teamAgentMapper->canUserAccess(
			(int)$teamAgent->getId(),
			$user->getUID(),
			$this->groupManager->getUserGroupIds($user),
		);
	}

	/**
	 * Whether the human requester of a team agent session still has the access to the team agent:
	 * the ACL is re-checked on every interaction, the requester may have been
	 * removed from the team agent access list since the session was created.
	 */
	public function canRequesterAccessTeamAgent(Session $session, string $humanUserId): bool {
		$teamAgent = $this->getTeamAgentByUserId($session->getUserId());
		if ($teamAgent === null) {
			return false;
		}
		$humanUser = $this->userManager->get($humanUserId);
		return $humanUser !== null && $this->canUserAccessTeamAgent($teamAgent, $humanUser);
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
