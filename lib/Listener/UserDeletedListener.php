<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\Service\AgentScopeService;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\SessionSummaryService;
use OCA\Assistant\Service\TeamAgentsService;
use OCP\DB\Exception;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {

	public function __construct(
		private ChatService $chatService,
		private AssignmentsService $assignmentsService,
		private LoggerInterface $logger,
		private SessionSummaryService $sessionSummaryService,
		private TeamAgentsService $teamAgentsService,
		private AgentScopeService $agentScopeService,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof UserDeletedEvent)) {
			return;
		}

		$userId = $event->getUid();

		try {
			$this->assignmentsService->deleteAllForUser($userId);
		} catch (InternalException $e) {
			$this->logger->error('Error while deleting assignments for user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->chatService->deleteAllUserChatData($userId);
		} catch (InternalException $e) {
			$this->logger->error('Error while deleting chat data for user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->sessionSummaryService->deleteSummaryJobsForUser($userId);
		} catch (InternalException $e) {
			$this->logger->error('Error while deleting summary jobs for user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->teamAgentsService->deleteTeamAgentForUser($userId);
		} catch (Exception $e) {
			$this->logger->error('Error while deleting team agent data for user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->chatService->deleteAllTeamAgentChatDataOfRequester($userId);
		} catch (InternalException $e) {
			$this->logger->error('Error while deleting the team agent chat data requested by user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->assignmentsService->deleteAllForRequester($userId);
		} catch (InternalException $e) {
			$this->logger->error('Error while deleting the assignments requested by user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->teamAgentsService->deleteTeamAgentAclEntries(TeamAgentsService::ACL_TYPE_USER, $userId);
		} catch (Exception $e) {
			$this->logger->error('Error while deleting the team agent ACL entries of user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->agentScopeService->deleteForUser($userId);
		} catch (InternalException $e) {
			$this->logger->error('Error while deleting the agent scope of user ' . $userId, ['exception' => $e]);
		}
	}
}
