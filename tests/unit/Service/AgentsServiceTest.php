<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\Agent;
use OCA\Assistant\Db\AgentMapper;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AgentsService;
use OCA\Assistant\Service\AgentStatusService;
use OCA\Assistant\Service\AgentUserException;
use OCA\Assistant\Service\AgentUserService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\SessionSummaryService;
use OCP\DB\Exception;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class AgentsServiceTest extends TestCase {

	private AgentMapper|MockObject $agentMapper;
	private AgentUserService&MockObject $agentUserService;
	private AgentStatusService&MockObject $agentStatusService;
	private IUserManager&MockObject $userManager;
	private IGroupManager&MockObject $groupManager;
	private LoggerInterface&MockObject $logger;
	private IL10N&MockObject $l10n;
	private AgentsService $service;
	private ChatService&MockObject $chatService;
	private SessionMapper&MockObject $sessionMapper;
	private SessionSummaryService&MockObject $sessionSummaryService;

	protected function setUp(): void {
		parent::setUp();
		$this->agentMapper = $this->createMock(AgentMapper::class);
		$this->agentUserService = $this->createMock(AgentUserService::class);
		$this->agentStatusService = $this->createMock(AgentStatusService::class);
		$this->agentStatusService->method('getDefaultStatusMessage')
			->willReturn('Default status');
		$this->chatService = $this->createMock(ChatService::class);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->sessionSummaryService = $this->createMock(SessionSummaryService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => str_replace('%s', (string)($parameters[0] ?? ''), $text)
		);

		$this->service = new AgentsService(
			$this->agentMapper,
			$this->agentUserService,
			$this->agentStatusService,
			$this->chatService,
			$this->sessionMapper,
			$this->sessionSummaryService,
			$this->userManager,
			$this->groupManager,
			$this->logger,
			$this->l10n,
		);
	}

	public function testCreateAgentProvisionsTheUserAndStoresTheAgent(): void {
		$this->agentUserService->expects($this->once())
			->method('createAgentUser')
			->with('Code Agent', 'code_agent');
		$this->agentStatusService->expects($this->once())
			->method('setAgentStatus')
			->with('code_agent', 'Default status');

		$stored = null;
		$this->agentMapper->method('insert')
			->willReturnCallback(static function ($agent) use (&$stored) {
				$agent->setId(7);
				$stored = $agent;
				return $agent;
			});

		$agent = $this->service->createAgent('Code Agent', 'code_agent', 'Be nice.', 'tool:code');
		$this->assertSame('code_agent', $agent->getUserId());
		$this->assertSame('Be nice.', $agent->getPersonality());
		$this->assertSame('tool:code', $agent->getScope());
		$this->assertSame(7, $agent->getId());
		$this->assertSame(0, $agent->getRestricted());
	}

	public function testCreateAgentWithAccessList(): void {
		$this->agentUserService->expects($this->once())
			->method('createAgentUser');
		$this->agentStatusService->expects($this->once())
			->method('setAgentStatus')
			->with('code_agent', 'Default status');

		$stored = null;
		$this->agentMapper->method('insert')
			->willReturnCallback(static function ($agent) use (&$stored) {
				$agent->setId(7);
				$stored = $agent;
				return $agent;
			});
		$this->agentMapper->expects($this->once())
			->method('setAcl')
			->with(7, [
				['type' => 'user', 'target' => 'user1'],
				['type' => 'group', 'target' => 'group1'],
			], true);

		$agent = $this->service->createAgent('Code Agent', 'code_agent', '', '', ['user1'], ['group1']);
		// the inserted row must already carry the restriction flag: between
		// the insert and the ACL write, an excluded user must not pass the
		// access check
		$this->assertSame(1, $stored->getRestricted());
		// the returned agent must reflect the stored flag
		$this->assertSame(1, $agent->getRestricted());
	}

	/**
	 * Restricting an agent without selecting anybody stores an empty access
	 * list with the restriction flag: nobody can use the agent.
	 */
	public function testCreateAgentRestrictedWithoutAccessListStoresAnEmptyRestrictedAcl(): void {
		$this->agentUserService->expects($this->once())
			->method('createAgentUser');
		$this->agentStatusService->expects($this->once())
			->method('setAgentStatus')
			->with('code_agent', 'Default status');
		$this->agentMapper->method('insert')
			->willReturnCallback(static function ($agent) {
				$agent->setId(7);
				return $agent;
			});
		$this->agentMapper->expects($this->once())
			->method('setAcl')
			->with(7, [], true);

		$this->service->createAgent('Code Agent', 'code_agent', '', '', restrictAccess: true);
	}

	public function testCreateAgentWithoutAccessListStoresNoAcl(): void {
		$this->agentUserService->expects($this->once())
			->method('createAgentUser');
		$this->agentStatusService->expects($this->once())
			->method('setAgentStatus')
			->with('code_agent', 'Default status');
		$this->agentMapper->method('insert')
			->willReturnCallback(static function ($agent) {
				$agent->setId(7);
				return $agent;
			});
		$this->agentMapper->expects($this->never())
			->method('setAcl');

		$this->service->createAgent('Code Agent', 'code_agent', '', '');
	}

	public function testCreateAgentFailsIfUserProvisioningFails(): void {
		$this->agentUserService->expects($this->once())
			->method('createAgentUser')
			->willThrowException(new AgentUserException('taken'));
		$this->agentMapper->expects($this->never())->method('insert');

		$this->expectException(AgentUserException::class);
		$this->service->createAgent('Code Agent', 'code_agent', 'Be nice.', '');
	}

	/**
	 * When storing the agent fails after its NC user account was created, the
	 * account must not be left orphaned: the agent row and the user are
	 * deleted again.
	 */
	public function testCreateAgentRollsBackWhenStoringTheAgentFails(): void {
		$this->agentUserService->expects($this->once())->method('createAgentUser');
		$this->agentMapper->method('insert')->willThrowException(new Exception('database error'));
		// no agent row to delete when the insert itself failed
		$this->agentMapper->expects($this->once())->method('deleteAgent');
		$this->agentUserService->expects($this->once())
			->method('deleteAgentUser')
			->with('code_agent');

		$this->expectException(Exception::class);
		$this->service->createAgent('Code Agent', 'code_agent', 'Be nice.', '');
	}

	/**
	 * When the access control or the status could not be applied after the
	 * agent was stored, the half-created agent is deleted again: the admin
	 * gets an error and can retry with a clean state.
	 */
	public function testCreateAgentRollsBackWhenTheAccessControlFails(): void {
		$this->agentUserService->expects($this->once())->method('createAgentUser');
		$this->agentMapper->method('insert')->willReturnCallback(static function (Agent $agent) {
			$agent->setId(7);
			return $agent;
		});
		$this->agentMapper->method('setAcl')->willThrowException(new Exception('database error'));
		$deletedAgent = null;
		$this->agentMapper->expects($this->once())
			->method('deleteAgent')
			->willReturnCallback(static function (Agent $agent) use (&$deletedAgent): Agent {
				$deletedAgent = $agent;
				return $agent;
			});
		$this->agentUserService->expects($this->once())->method('deleteAgentUser');

		try {
			$this->service->createAgent('Code Agent', 'code_agent', '', '', ['user1']);
			self::fail('The creation failure must be reported');
		} catch (Exception $e) {
			// the half-created agent row is the one deleted: asserting outside
			// the callback, the rollback handler also swallows assertion
			// failures happening inside it
			self::assertNotNull($deletedAgent);
			self::assertSame(7, $deletedAgent->getId());
		}
	}

	public function testCreateAgentAppliesTheGivenStatus(): void {
		$this->agentUserService->expects($this->once())
			->method('createAgentUser');
		$this->agentStatusService->expects($this->once())
			->method('setAgentStatus')
			->with('code_agent', 'Busy until tomorrow');
		$this->agentMapper->method('insert')
			->willReturnCallback(static function ($agent) {
				$agent->setId(7);
				return $agent;
			});

		$this->service->createAgent('Code Agent', 'code_agent', '', '', status: 'Busy until tomorrow');
	}

	public function testCreateAgentRejectsATooLongStatus(): void {
		$this->agentUserService->expects($this->never())->method('createAgentUser');
		$this->agentStatusService->expects($this->never())->method('setAgentStatus');

		$this->expectException(AgentUserException::class);
		$this->service->createAgent('Code Agent', 'code_agent', '', '',
			status: str_repeat('a', AgentStatusService::MAX_STATUS_MESSAGE_LENGTH + 1));
	}

	/**
	 * The scope has the same limit as on update: an agent created with a
	 * longer scope could not be saved again from the edit form.
	 */
	public function testCreateAgentRejectsATooLongScope(): void {
		$this->agentUserService->expects($this->never())->method('createAgentUser');
		$this->agentStatusService->expects($this->never())->method('setAgentStatus');

		$this->expectException(AgentUserException::class);
		$this->expectExceptionMessage('The agent scope is too long');
		$this->service->createAgent('Code Agent', 'code_agent', '', str_repeat('a', 4_001));
	}

	public function testDeleteAgentDeletesTheChatSessionsOfTheAgent(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->expects($this->once())->method('deleteAgent')->with($agent);
		$this->sessionMapper->method('getAllUserSessions')->willReturnCallback(
			static function () {
				$session = new \OCA\Assistant\Db\ChattyLLM\Session();
				$session->setId(3);
				yield $session;
			}
		);
		$this->chatService->expects($this->once())->method('deleteSessions')->with('agent1', [3]);
		$this->sessionSummaryService->expects($this->once())->method('deleteSummaryJobsForUser')->with('agent1');
		$this->userManager->expects($this->never())->method('get');

		$this->service->deleteAgent(5, false);
	}

	public function testDeleteAgentSucceedsWhenTheChatDataDeletionFails(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->expects($this->once())->method('deleteAgent');
		$this->sessionMapper->method('getAllUserSessions')
			->willThrowException(new \OCP\DB\Exception('db down'));
		$this->chatService->expects($this->never())->method('deleteSessions');
		$this->sessionSummaryService->expects($this->once())->method('deleteSummaryJobsForUser');

		$this->service->deleteAgent(5, false);
	}

	public function testDeleteAgentWithoutUserDeletion(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->expects($this->once())->method('deleteAgent')->with($agent);
		$this->sessionMapper->method('getAllUserSessions')->willReturnCallback(static fn (): \Generator => yield from []);
		$this->userManager->expects($this->never())->method('get');

		$this->service->deleteAgent(5, false);
	}

	public function testDeleteAgentWithDuplicatedRowIsANoOp(): void {
		$this->agentMapper->method('getById')
			->willThrowException(new \OCP\AppFramework\Db\MultipleObjectsReturnedException('duplicated'));
		$this->agentMapper->expects($this->never())->method('deleteAgent');
		$this->userManager->expects($this->never())->method('get');

		$this->service->deleteAgent(5, true);
	}

	public function testDeleteAgentWithUserDeletion(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->expects($this->once())->method('deleteAgent')->with($agent);
		$this->sessionMapper->method('getAllUserSessions')->willReturnCallback(static fn (): \Generator => yield from []);

		$user = $this->createMock(IUser::class);
		$user->expects($this->once())->method('delete');
		$this->userManager->expects($this->once())->method('get')->with('agent1')->willReturn($user);

		$this->service->deleteAgent(5, true);
	}

	public function testDeleteAgentKeepsTheUserIfDeleteFails(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->expects($this->once())->method('deleteAgent')
			->willThrowException(new \OCP\DB\Exception('db down'));
		$this->sessionMapper->expects($this->never())->method('getAllUserSessions');
		$this->userManager->expects($this->never())->method('get');

		$this->expectException(\OCP\DB\Exception::class);
		$this->service->deleteAgent(5, true);
	}

	public function testDeleteAgentForUserDeletesTheAgentEntity(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getByUserId')->willReturn($agent);
		$this->agentMapper->expects($this->once())->method('deleteAgent')->with($agent);

		$this->service->deleteAgentForUser('agent1');
	}

	public function testDeleteAgentForUserWithoutAgentIsANoOp(): void {
		$this->agentMapper->method('getByUserId')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('not an agent'));
		$this->agentMapper->expects($this->never())->method('deleteAgent');

		$this->service->deleteAgentForUser('user1');
	}

	public function testUpdateAgent() {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentStatusService->expects($this->never())->method('setAgentStatus');
		$this->agentMapper->expects($this->once())->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});

		$updated = $this->service->updateAgent(5, personality: 'New personality');
		$this->assertSame('New personality', $updated->getPersonality());
	}

	public function testUpdateAgentSetsTheStatus(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentStatusService->expects($this->once())
			->method('setAgentStatus')
			->with('agent1', 'New status');
		$this->agentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});

		$this->service->updateAgent(5, status: 'New status');
	}

	/**
	 * An empty status on update means "use the default status message", like
	 * on creation: clearing the message would leave the agent user without
	 * any status in Talk while the admin list still shows the default one.
	 */
	public function testUpdateAgentWithEmptyStatusAppliesTheDefaultMessage(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentStatusService->expects($this->once())
			->method('setAgentStatus')
			->with('agent1', 'Default status');
		$this->agentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});

		$this->service->updateAgent(5, status: '');
	}

	public function testUpdateAgentRejectsATooLongStatus(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentStatusService->expects($this->never())->method('setAgentStatus');
		$this->agentMapper->expects($this->never())->method('update');

		$this->expectException(AgentUserException::class);
		$this->service->updateAgent(5, status: str_repeat('a', AgentStatusService::MAX_STATUS_MESSAGE_LENGTH + 1));
	}

	public function testUpdateAgentKeepsTheAccessWhenNotProvided(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->agentMapper->expects($this->never())->method('setAcl');
		$this->agentMapper->expects($this->never())->method('getAcl');

		$this->service->updateAgent(5, personality: 'New personality');
	}

	public function testUpdateAgentReplacesTheUsersAccessOnly(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->agentMapper->expects($this->once())->method('getAcl')
			->with(5)
			->willReturn([
				['type' => 'user', 'target' => 'user1'],
				['type' => 'group', 'target' => 'group1'],
			]);
		$this->agentMapper->expects($this->once())->method('setAcl')
			->with(5, [
				['type' => 'user', 'target' => 'user2'],
				['type' => 'group', 'target' => 'group1'],
			], true);

		$agent = $this->service->updateAgent(5, accessUsers: ['user2']);
		// setAcl only stores the flag in the database: the returned agent
		// must reflect it, the controller serializes it right away
		$this->assertSame(1, $agent->getRestricted());
	}

	/**
	 * The access restriction is explicit: saving an agent whose access list
	 * became empty (e.g. its last allowed user was deleted) while keeping the
	 * restriction must not open the agent to every user.
	 */
	public function testUpdateAgentKeepsTheRestrictionWhenTheListBecomesEmpty(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$agent->setRestricted(1);
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->agentMapper->method('getAcl')->willReturn([]);
		$this->agentMapper->expects($this->once())->method('setAcl')
			->with(5, [], true);

		$this->service->updateAgent(5, personality: 'New personality', accessUsers: [], accessGroups: [], restrictAccess: true);
	}

	public function testUpdateAgentUnrestrictsTheAgentWithAnEmptyList(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->agentMapper->method('getAcl')->willReturn([]);
		$this->agentMapper->expects($this->once())->method('setAcl')
			->with(5, [], false);

		$this->service->updateAgent(5, accessUsers: [], accessGroups: [], restrictAccess: false);
	}

	/**
	 * API callers that do not send the restriction flag get the previous
	 * behavior: the restriction is derived from the resulting access list.
	 */
	public function testUpdateAgentWithoutRestrictAccessDerivesItFromTheEntries(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$this->agentMapper->method('getById')->willReturn($agent);
		$this->agentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->agentMapper->method('getAcl')->willReturn([]);
		$this->agentMapper->expects($this->once())->method('setAcl')
			->with(5, [], false);

		$this->service->updateAgent(5, accessUsers: []);
	}

	public function testCanUserAccessAgentChecksTheUserGroups(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$this->groupManager->method('getUserGroupIds')->with($user)->willReturn(['group1']);
		$this->agentMapper->expects($this->once())
			->method('canUserAccess')
			->with(5, 'user1', ['group1'])
			->willReturn(true);

		$this->assertTrue($this->service->canUserAccessAgent($agent, $user));
	}

	public function testGetAgentAccessSplitsUsersAndGroups(): void {
		$this->agentMapper->expects($this->once())
			->method('getAcl')
			->with(5)
			->willReturn([
				['type' => 'user', 'target' => 'user1'],
				['type' => 'group', 'target' => 'group1'],
				['type' => 'user', 'target' => 'user2'],
			]);

		$access = $this->service->getAgentAccess(5);
		$this->assertSame(['user1', 'user2'], $access['users']);
		$this->assertSame(['group1'], $access['groups']);
	}

	public function testSerializeAgentExposesTheCustomAndEffectiveStatus(): void {
		$agent = $this->createAgentEntity(5, 'agent1');
		$agent->setRestricted(1);
		$this->agentMapper->method('getAcl')->willReturn([]);
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn('Agent One');
		$this->userManager->method('get')->with('agent1')->willReturn($user);
		$this->agentStatusService->method('getStatus')->with('agent1')->willReturn('Custom status');
		$this->agentStatusService->method('getCustomMessage')->with('agent1')->willReturn('Custom status');

		$serialized = $this->service->serializeAgent($agent);
		$this->assertSame(5, $serialized['id']);
		$this->assertSame('agent1', $serialized['user_id']);
		$this->assertSame('Agent One', $serialized['display_name']);
		$this->assertSame('Custom status', $serialized['status']);
		$this->assertSame('Custom status', $serialized['custom_status']);
		$this->assertTrue($serialized['restricted']);
		$this->assertSame([], $serialized['access_users']);
		$this->assertSame([], $serialized['access_groups']);
	}

	private function createAgentEntity(int $id, string $userId): \OCA\Assistant\Db\Agent {
		$agent = new \OCA\Assistant\Db\Agent();
		$agent->setId($id);
		$agent->setUserId($userId);
		$agent->setPersonality('Be nice.');
		return $agent;
	}
}
