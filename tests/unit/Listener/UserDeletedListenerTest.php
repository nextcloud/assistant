<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Listener\UserDeletedListener;
use OCA\Assistant\Service\AgentScopeService;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\SessionSummaryService;
use OCA\Assistant\Service\TeamAgentsService;
use OCP\DB\Exception;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * When a user (regular or team agent) is deleted outside of this app,
 * all assistant data of that user must be cleaned up.
 */
class UserDeletedListenerTest extends TestCase {

	private ChatService&MockObject $chatService;
	private AssignmentsService&MockObject $assignmentsService;
	private SessionSummaryService&MockObject $sessionSummaryService;
	private TeamAgentsService&MockObject $teamAgentsService;
	private AgentScopeService&MockObject $agentScopeService;
	private LoggerInterface&MockObject $logger;
	private UserDeletedListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->chatService = $this->createMock(ChatService::class);
		$this->assignmentsService = $this->createMock(AssignmentsService::class);
		$this->sessionSummaryService = $this->createMock(SessionSummaryService::class);
		$this->teamAgentsService = $this->createMock(TeamAgentsService::class);
		$this->agentScopeService = $this->createMock(AgentScopeService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->listener = new UserDeletedListener(
			$this->chatService,
			$this->assignmentsService,
			$this->logger,
			$this->sessionSummaryService,
			$this->teamAgentsService,
			$this->agentScopeService,
		);
	}

	private function handleEvent(string $userId): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUid')->willReturn($userId);
		$this->listener->handle(new UserDeletedEvent($user));
	}

	public function testAllUserDataIsDeleted(): void {
		$this->assignmentsService->expects($this->once())
			->method('deleteAllForUser')
			->with('agent1');
		$this->chatService->expects($this->once())
			->method('deleteAllUserChatData')
			->with('agent1');
		$this->sessionSummaryService->expects($this->once())
			->method('deleteSummaryJobsForUser')
			->with('agent1');
		$this->teamAgentsService->expects($this->once())
			->method('deleteTeamAgentForUser')
			->with('agent1');
		$this->agentScopeService->expects($this->once())
			->method('deleteForUser')
			->with('agent1');

		$this->handleEvent('agent1');
	}

	/**
	 * When the deleted user was the human requester of a team agent, the team agent data
	 * ordered by or dedicated to them is deleted too: the team agent sessions and
	 * messages requested by them, the assignments they ordered through a team agent
	 * and their entries in the team agent ACLs.
	 */
	public function testAllRequesterDataIsDeleted(): void {
		$this->chatService->expects($this->once())
			->method('deleteAllTeamAgentChatDataOfRequester')
			->with('user1');
		$this->assignmentsService->expects($this->once())
			->method('deleteAllForRequester')
			->with('user1');
		$this->teamAgentsService->expects($this->once())
			->method('deleteTeamAgentAclEntries')
			->with(TeamAgentsService::ACL_TYPE_USER, 'user1');

		$this->handleEvent('user1');
	}

	public function testRequesterDataErrorDoesNotStopOtherCleanups(): void {
		$this->chatService->expects($this->once())
			->method('deleteAllTeamAgentChatDataOfRequester')
			->willThrowException(new InternalException('DB error'));
		$this->assignmentsService->expects($this->once())->method('deleteAllForRequester');
		$this->teamAgentsService->expects($this->once())
			->method('deleteTeamAgentAclEntries')
			->with(TeamAgentsService::ACL_TYPE_USER, 'user1');
		$this->logger->expects($this->atLeastOnce())
			->method('error')
			->with($this->stringContains('team agent chat data'), $this->anything());

		$this->handleEvent('user1');
	}

	public function testAssignmentErrorDoesNotStopOtherCleanups(): void {
		$this->assignmentsService->expects($this->once())
			->method('deleteAllForUser')
			->willThrowException(new InternalException('DB error'));
		$this->chatService->expects($this->once())->method('deleteAllUserChatData');
		$this->sessionSummaryService->expects($this->once())->method('deleteSummaryJobsForUser');
		$this->teamAgentsService->expects($this->once())->method('deleteTeamAgentForUser');
		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains('assignments'), $this->anything());

		$this->handleEvent('user1');
	}

	public function testTeamAgentErrorDoesNotStopOtherCleanups(): void {
		$this->teamAgentsService->expects($this->once())
			->method('deleteTeamAgentForUser')
			->willThrowException(new Exception('DB error'));
		$this->assignmentsService->expects($this->once())->method('deleteAllForUser');
		$this->chatService->expects($this->once())->method('deleteAllUserChatData');
		$this->sessionSummaryService->expects($this->once())->method('deleteSummaryJobsForUser');
		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains('team agent data'), $this->anything());

		$this->handleEvent('user1');
	}

	public function testAgentScopeErrorIsLogged(): void {
		$this->agentScopeService->expects($this->once())
			->method('deleteForUser')
			->willThrowException(new InternalException('DB error'));
		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains('agent scope'), $this->anything());

		$this->handleEvent('user1');
	}

	public function testOtherEventsAreIgnored(): void {
		$event = new \OCP\EventDispatcher\GenericEvent();
		$this->assignmentsService->expects($this->never())->method('deleteAllForUser');
		$this->chatService->expects($this->never())->method('deleteAllUserChatData');
		$this->sessionSummaryService->expects($this->never())->method('deleteSummaryJobsForUser');
		$this->teamAgentsService->expects($this->never())->method('deleteTeamAgentForUser');

		$this->listener->handle($event);
	}
}
