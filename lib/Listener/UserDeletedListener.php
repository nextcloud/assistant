<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\Service\AgentsService;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\SessionSummaryService;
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
		private AgentsService $agentsService,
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
			$this->agentsService->deleteAgentForUser($userId);
		} catch (Exception $e) {
			$this->logger->error('Error while deleting agent data for user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->chatService->deleteAllAgentChatDataOfRequester($userId);
		} catch (InternalException $e) {
			$this->logger->error('Error while deleting the agent chat data requested by user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->assignmentsService->deleteAllForRequester($userId);
		} catch (InternalException $e) {
			$this->logger->error('Error while deleting the assignments requested by user ' . $userId, ['exception' => $e]);
		}

		try {
			$this->agentsService->deleteAgentAclEntries(AgentsService::ACL_TYPE_USER, $userId);
		} catch (Exception $e) {
			$this->logger->error('Error while deleting the agent ACL entries of user ' . $userId, ['exception' => $e]);
		}
	}
}
