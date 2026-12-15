<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Db\TeamAgent;
use OCA\Assistant\Db\TeamAgentMapper;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\SessionSummaryService;
use OCA\Assistant\Service\TeamAgentsService;
use OCA\Assistant\Service\TeamAgentStatusService;
use OCA\Assistant\Service\TeamAgentUserException;
use OCA\Assistant\Service\TeamAgentUserService;
use OCP\DB\Exception;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TeamAgentsServiceTest extends TestCase {

	private TeamAgentMapper|MockObject $teamAgentMapper;
	private TeamAgentUserService&MockObject $teamAgentUserService;
	private TeamAgentStatusService&MockObject $teamAgentStatusService;
	private IUserManager&MockObject $userManager;
	private IGroupManager&MockObject $groupManager;
	private LoggerInterface&MockObject $logger;
	private IL10N&MockObject $l10n;
	private TeamAgentsService $service;
	private ChatService&MockObject $chatService;
	private SessionMapper&MockObject $sessionMapper;
	private SessionSummaryService&MockObject $sessionSummaryService;

	protected function setUp(): void {
		parent::setUp();
		$this->teamAgentMapper = $this->createMock(TeamAgentMapper::class);
		$this->teamAgentUserService = $this->createMock(TeamAgentUserService::class);
		$this->teamAgentStatusService = $this->createMock(TeamAgentStatusService::class);
		$this->teamAgentStatusService->method('getDefaultStatusMessage')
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

		$this->service = new TeamAgentsService(
			$this->teamAgentMapper,
			$this->teamAgentUserService,
			$this->teamAgentStatusService,
			$this->chatService,
			$this->sessionMapper,
			$this->sessionSummaryService,
			$this->userManager,
			$this->groupManager,
			$this->logger,
			$this->l10n,
		);
	}

	public function testCreateTeamAgentProvisionsTheUserAndStoresTheTeamAgent(): void {
		$this->teamAgentUserService->expects($this->once())
			->method('createTeamAgentUser')
			->with('Code TeamAgent', 'code_agent');
		$this->teamAgentStatusService->expects($this->once())
			->method('setTeamAgentStatus')
			->with('code_agent', 'Default status');

		$stored = null;
		$this->teamAgentMapper->method('insert')
			->willReturnCallback(static function ($teamAgent) use (&$stored) {
				$teamAgent->setId(7);
				$stored = $teamAgent;
				return $teamAgent;
			});

		$teamAgent = $this->service->createTeamAgent('Code TeamAgent', 'code_agent', 'Be nice.');
		$this->assertSame('code_agent', $teamAgent->getUserId());
		$this->assertSame('Be nice.', $teamAgent->getPersonality());
		$this->assertSame(7, $teamAgent->getId());
		$this->assertSame(0, $teamAgent->getRestricted());
	}

	public function testCreateTeamAgentWithAccessList(): void {
		$this->teamAgentUserService->expects($this->once())
			->method('createTeamAgentUser');
		$this->teamAgentStatusService->expects($this->once())
			->method('setTeamAgentStatus')
			->with('code_agent', 'Default status');

		$stored = null;
		$this->teamAgentMapper->method('insert')
			->willReturnCallback(static function ($teamAgent) use (&$stored) {
				$teamAgent->setId(7);
				$stored = $teamAgent;
				return $teamAgent;
			});
		$this->teamAgentMapper->expects($this->once())
			->method('setAcl')
			->with(7, [
				['type' => 'user', 'target' => 'user1'],
				['type' => 'group', 'target' => 'group1'],
			], true);

		$teamAgent = $this->service->createTeamAgent('Code TeamAgent', 'code_agent', '', ['user1'], ['group1']);
		// the inserted row must already carry the restriction flag: between
		// the insert and the ACL write, an excluded user must not pass the
		// access check
		$this->assertSame(1, $stored->getRestricted());
		// the returned team agent must reflect the stored flag
		$this->assertSame(1, $teamAgent->getRestricted());
	}

	/**
	 * Restricting a team agent without selecting anybody stores an empty access
	 * list with the restriction flag: nobody can use the team agent.
	 */
	public function testCreateTeamAgentRestrictedWithoutAccessListStoresAnEmptyRestrictedAcl(): void {
		$this->teamAgentUserService->expects($this->once())
			->method('createTeamAgentUser');
		$this->teamAgentStatusService->expects($this->once())
			->method('setTeamAgentStatus')
			->with('code_agent', 'Default status');
		$this->teamAgentMapper->method('insert')
			->willReturnCallback(static function ($teamAgent) {
				$teamAgent->setId(7);
				return $teamAgent;
			});
		$this->teamAgentMapper->expects($this->once())
			->method('setAcl')
			->with(7, [], true);

		$this->service->createTeamAgent('Code TeamAgent', 'code_agent', '', restrictAccess: true);
	}

	public function testCreateTeamAgentWithoutAccessListStoresNoAcl(): void {
		$this->teamAgentUserService->expects($this->once())
			->method('createTeamAgentUser');
		$this->teamAgentStatusService->expects($this->once())
			->method('setTeamAgentStatus')
			->with('code_agent', 'Default status');
		$this->teamAgentMapper->method('insert')
			->willReturnCallback(static function ($teamAgent) {
				$teamAgent->setId(7);
				return $teamAgent;
			});
		$this->teamAgentMapper->expects($this->never())
			->method('setAcl');

		$this->service->createTeamAgent('Code TeamAgent', 'code_agent', '');
	}

	public function testCreateTeamAgentFailsIfUserProvisioningFails(): void {
		$this->teamAgentUserService->expects($this->once())
			->method('createTeamAgentUser')
			->willThrowException(new TeamAgentUserException('taken'));
		$this->teamAgentMapper->expects($this->never())->method('insert');

		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgent('Code TeamAgent', 'code_agent', 'Be nice.');
	}

	/**
	 * When storing the team agent fails after its NC user account was created, the
	 * account must not be left orphaned: the team agent row and the user are
	 * deleted again.
	 */
	public function testCreateTeamAgentRollsBackWhenStoringTheTeamAgentFails(): void {
		$this->teamAgentUserService->expects($this->once())->method('createTeamAgentUser');
		$this->teamAgentMapper->method('insert')->willThrowException(new Exception('database error'));
		// no team agent row to delete when the insert itself failed
		$this->teamAgentMapper->expects($this->once())->method('deleteTeamAgent');
		$this->teamAgentUserService->expects($this->once())
			->method('deleteTeamAgentUser')
			->with('code_agent');

		$this->expectException(Exception::class);
		$this->service->createTeamAgent('Code TeamAgent', 'code_agent', 'Be nice.');
	}

	/**
	 * When the access control or the status could not be applied after the
	 * team agent was stored, the half-created team agent is deleted again: the admin
	 * gets an error and can retry with a clean state.
	 */
	public function testCreateTeamAgentRollsBackWhenTheAccessControlFails(): void {
		$this->teamAgentUserService->expects($this->once())->method('createTeamAgentUser');
		$this->teamAgentMapper->method('insert')->willReturnCallback(static function (TeamAgent $teamAgent) {
			$teamAgent->setId(7);
			return $teamAgent;
		});
		$this->teamAgentMapper->method('setAcl')->willThrowException(new Exception('database error'));
		$deletedTeamAgent = null;
		$this->teamAgentMapper->expects($this->once())
			->method('deleteTeamAgent')
			->willReturnCallback(static function (TeamAgent $teamAgent) use (&$deletedTeamAgent): TeamAgent {
				$deletedTeamAgent = $teamAgent;
				return $teamAgent;
			});
		$this->teamAgentUserService->expects($this->once())->method('deleteTeamAgentUser');

		try {
			$this->service->createTeamAgent('Code TeamAgent', 'code_agent', '', ['user1']);
			self::fail('The creation failure must be reported');
		} catch (Exception $e) {
			// the half-created team agent row is the one deleted: asserting outside
			// the callback, the rollback handler also swallows assertion
			// failures happening inside it
			self::assertNotNull($deletedTeamAgent);
			self::assertSame(7, $deletedTeamAgent->getId());
		}
	}

	public function testCreateTeamAgentAppliesTheGivenStatus(): void {
		$this->teamAgentUserService->expects($this->once())
			->method('createTeamAgentUser');
		$this->teamAgentStatusService->expects($this->once())
			->method('setTeamAgentStatus')
			->with('code_agent', 'Busy until tomorrow');
		$this->teamAgentMapper->method('insert')
			->willReturnCallback(static function ($teamAgent) {
				$teamAgent->setId(7);
				return $teamAgent;
			});

		$this->service->createTeamAgent('Code TeamAgent', 'code_agent', '', status: 'Busy until tomorrow');
	}

	public function testCreateTeamAgentRejectsATooLongStatus(): void {
		$this->teamAgentUserService->expects($this->never())->method('createTeamAgentUser');
		$this->teamAgentStatusService->expects($this->never())->method('setTeamAgentStatus');

		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgent('Code TeamAgent', 'code_agent', '',
			status: str_repeat('a', TeamAgentStatusService::MAX_STATUS_MESSAGE_LENGTH + 1));
	}

	public function testDeleteTeamAgentDeletesTheChatSessionsOfTheTeamAgent(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->expects($this->once())->method('deleteTeamAgent')->with($teamAgent);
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

		$this->service->deleteTeamAgent(5, false);
	}

	public function testDeleteTeamAgentSucceedsWhenTheChatDataDeletionFails(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->expects($this->once())->method('deleteTeamAgent');
		$this->sessionMapper->method('getAllUserSessions')
			->willThrowException(new \OCP\DB\Exception('db down'));
		$this->chatService->expects($this->never())->method('deleteSessions');
		$this->sessionSummaryService->expects($this->once())->method('deleteSummaryJobsForUser');

		$this->service->deleteTeamAgent(5, false);
	}

	public function testDeleteTeamAgentWithoutUserDeletion(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->expects($this->once())->method('deleteTeamAgent')->with($teamAgent);
		$this->sessionMapper->method('getAllUserSessions')->willReturnCallback(static fn (): \Generator => yield from []);
		$this->userManager->expects($this->never())->method('get');

		$this->service->deleteTeamAgent(5, false);
	}

	public function testDeleteTeamAgentWithDuplicatedRowIsANoOp(): void {
		$this->teamAgentMapper->method('getById')
			->willThrowException(new \OCP\AppFramework\Db\MultipleObjectsReturnedException('duplicated'));
		$this->teamAgentMapper->expects($this->never())->method('deleteTeamAgent');
		$this->userManager->expects($this->never())->method('get');

		$this->service->deleteTeamAgent(5, true);
	}

	public function testDeleteTeamAgentWithUserDeletion(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->expects($this->once())->method('deleteTeamAgent')->with($teamAgent);
		$this->sessionMapper->method('getAllUserSessions')->willReturnCallback(static fn (): \Generator => yield from []);

		$user = $this->createMock(IUser::class);
		$user->expects($this->once())->method('delete');
		$this->userManager->expects($this->once())->method('get')->with('agent1')->willReturn($user);

		$this->service->deleteTeamAgent(5, true);
	}

	public function testDeleteTeamAgentKeepsTheUserIfDeleteFails(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->expects($this->once())->method('deleteTeamAgent')
			->willThrowException(new \OCP\DB\Exception('db down'));
		$this->sessionMapper->expects($this->never())->method('getAllUserSessions');
		$this->userManager->expects($this->never())->method('get');

		$this->expectException(\OCP\DB\Exception::class);
		$this->service->deleteTeamAgent(5, true);
	}

	public function testDeleteTeamAgentForUserDeletesTheTeamAgentEntity(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getByUserId')->willReturn($teamAgent);
		$this->teamAgentMapper->expects($this->once())->method('deleteTeamAgent')->with($teamAgent);

		$this->service->deleteTeamAgentForUser('agent1');
	}

	public function testDeleteTeamAgentForUserWithoutTeamAgentIsANoOp(): void {
		$this->teamAgentMapper->method('getByUserId')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('not a team agent'));
		$this->teamAgentMapper->expects($this->never())->method('deleteTeamAgent');

		$this->service->deleteTeamAgentForUser('user1');
	}

	public function testUpdateTeamAgent() {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentStatusService->expects($this->never())->method('setTeamAgentStatus');
		$this->teamAgentMapper->expects($this->once())->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});

		$updated = $this->service->updateTeamAgent(5, personality: 'New personality');
		$this->assertSame('New personality', $updated->getPersonality());
	}

	public function testUpdateTeamAgentSetsTheStatus(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentStatusService->expects($this->once())
			->method('setTeamAgentStatus')
			->with('agent1', 'New status');
		$this->teamAgentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});

		$this->service->updateTeamAgent(5, status: 'New status');
	}

	/**
	 * An empty status on update means "use the default status message", like
	 * on creation: clearing the message would leave the team agent user without
	 * any status in Talk while the admin list still shows the default one.
	 */
	public function testUpdateTeamAgentWithEmptyStatusAppliesTheDefaultMessage(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentStatusService->expects($this->once())
			->method('setTeamAgentStatus')
			->with('agent1', 'Default status');
		$this->teamAgentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});

		$this->service->updateTeamAgent(5, status: '');
	}

	public function testUpdateTeamAgentRejectsATooLongStatus(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentStatusService->expects($this->never())->method('setTeamAgentStatus');
		$this->teamAgentMapper->expects($this->never())->method('update');

		$this->expectException(TeamAgentUserException::class);
		$this->service->updateTeamAgent(5, status: str_repeat('a', TeamAgentStatusService::MAX_STATUS_MESSAGE_LENGTH + 1));
	}

	public function testUpdateTeamAgentKeepsTheAccessWhenNotProvided(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->teamAgentMapper->expects($this->never())->method('setAcl');
		$this->teamAgentMapper->expects($this->never())->method('getAcl');

		$this->service->updateTeamAgent(5, personality: 'New personality');
	}

	public function testUpdateTeamAgentReplacesTheUsersAccessOnly(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->teamAgentMapper->expects($this->once())->method('getAcl')
			->with(5)
			->willReturn([
				['type' => 'user', 'target' => 'user1'],
				['type' => 'group', 'target' => 'group1'],
			]);
		$this->teamAgentMapper->expects($this->once())->method('setAcl')
			->with(5, [
				['type' => 'user', 'target' => 'user2'],
				['type' => 'group', 'target' => 'group1'],
			], true);

		$teamAgent = $this->service->updateTeamAgent(5, accessUsers: ['user2']);
		// setAcl only stores the flag in the database: the returned team agent
		// must reflect it, the controller serializes it right away
		$this->assertSame(1, $teamAgent->getRestricted());
	}

	/**
	 * The access restriction is explicit: saving a team agent whose access list
	 * became empty (e.g. its last allowed user was deleted) while keeping the
	 * restriction must not open the team agent to every user.
	 */
	public function testUpdateTeamAgentKeepsTheRestrictionWhenTheListBecomesEmpty(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$teamAgent->setRestricted(1);
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->teamAgentMapper->method('getAcl')->willReturn([]);
		$this->teamAgentMapper->expects($this->once())->method('setAcl')
			->with(5, [], true);

		$this->service->updateTeamAgent(5, personality: 'New personality', accessUsers: [], accessGroups: [], restrictAccess: true);
	}

	public function testUpdateTeamAgentUnrestrictsTheTeamAgentWithAnEmptyList(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->teamAgentMapper->method('getAcl')->willReturn([]);
		$this->teamAgentMapper->expects($this->once())->method('setAcl')
			->with(5, [], false);

		$this->service->updateTeamAgent(5, accessUsers: [], accessGroups: [], restrictAccess: false);
	}

	/**
	 * API callers that do not send the restriction flag get the previous
	 * behavior: the restriction is derived from the resulting access list.
	 */
	public function testUpdateTeamAgentWithoutRestrictAccessDerivesItFromTheEntries(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$this->teamAgentMapper->method('getById')->willReturn($teamAgent);
		$this->teamAgentMapper->method('update')
			->willReturnCallback(static function ($updated) {
				return $updated;
			});
		$this->teamAgentMapper->method('getAcl')->willReturn([]);
		$this->teamAgentMapper->expects($this->once())->method('setAcl')
			->with(5, [], false);

		$this->service->updateTeamAgent(5, accessUsers: []);
	}

	public function testCanUserAccessTeamAgentChecksTheUserGroups(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$this->groupManager->method('getUserGroupIds')->with($user)->willReturn(['group1']);
		$this->teamAgentMapper->expects($this->once())
			->method('canUserAccess')
			->with(5, 'user1', ['group1'])
			->willReturn(true);

		$this->assertTrue($this->service->canUserAccessTeamAgent($teamAgent, $user));
	}

	public function testGetTeamAgentAccessSplitsUsersAndGroups(): void {
		$this->teamAgentMapper->expects($this->once())
			->method('getAcl')
			->with(5)
			->willReturn([
				['type' => 'user', 'target' => 'user1'],
				['type' => 'group', 'target' => 'group1'],
				['type' => 'user', 'target' => 'user2'],
			]);

		$access = $this->service->getTeamAgentAccess(5);
		$this->assertSame(['user1', 'user2'], $access['users']);
		$this->assertSame(['group1'], $access['groups']);
	}

	public function testSerializeTeamAgentExposesTheCustomAndEffectiveStatus(): void {
		$teamAgent = $this->createTeamAgentEntity(5, 'agent1');
		$teamAgent->setRestricted(1);
		$this->teamAgentMapper->method('getAcl')->willReturn([]);
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn('TeamAgent One');
		$this->userManager->method('get')->with('agent1')->willReturn($user);
		$this->teamAgentStatusService->method('getStatus')->with('agent1')->willReturn('Custom status');
		$this->teamAgentStatusService->method('getCustomMessage')->with('agent1')->willReturn('Custom status');

		$serialized = $this->service->serializeTeamAgent($teamAgent);
		$this->assertSame(5, $serialized['id']);
		$this->assertSame('agent1', $serialized['user_id']);
		$this->assertSame('TeamAgent One', $serialized['display_name']);
		$this->assertSame('Custom status', $serialized['status']);
		$this->assertSame('Custom status', $serialized['custom_status']);
		$this->assertTrue($serialized['restricted']);
		$this->assertSame([], $serialized['access_users']);
		$this->assertSame([], $serialized['access_groups']);
	}

	private function createTeamAgentEntity(int $id, string $userId): \OCA\Assistant\Db\TeamAgent {
		$teamAgent = new \OCA\Assistant\Db\TeamAgent();
		$teamAgent->setId($id);
		$teamAgent->setUserId($userId);
		$teamAgent->setPersonality('Be nice.');
		return $teamAgent;
	}
}
