<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Db\TeamAgent;
use OCA\Assistant\Service\AgencyActionService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\TaskProcessingService;
use OCA\Assistant\Service\TeamAgentsService;
use OCA\Assistant\Service\TeamAgentTalkFileService;
use OCA\Assistant\Service\TeamAgentTalkService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Comments\IComment;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * The automatic reactions of the team agent are not asserted here: they go through
 * the Talk ReactionManager, which is only available when Talk is installed.
 * The reaction bookkeeping is verified through the session state instead.
 */
class TeamAgentTalkServiceTest extends TestCase {

	private const TEAM_AGENT_USER_ID = 'team_agent_user';
	private const HUMAN_USER_ID = 'human_user';
	private const SESSION_ID = 42;
	private const ROOM_TOKEN = 'room-token';
	private const COMMENT_ID = 1234;

	private TeamAgentTalkService $service;
	private ChatService&MockObject $chatService;
	private SessionMapper&MockObject $sessionMapper;
	private IURLGenerator&MockObject $urlGenerator;
	private IL10N&MockObject $l10n;
	private TeamAgentsService&MockObject $teamAgentsService;
	private IUserManager&MockObject $userManager;
	private Session $session;

	protected function setUp(): void {
		parent::setUp();

		if (!class_exists('OCA\Talk\Room')) {
			$this->markTestSkipped('Talk is not installed');
		}

		$this->session = new Session();
		$this->session->setId(self::SESSION_ID);
		$this->session->setUserId(self::TEAM_AGENT_USER_ID);
		$this->session->setRequesterUserId(self::HUMAN_USER_ID);
		$this->session->setTeamAgentSeenRoomToken(self::ROOM_TOKEN);
		$this->session->setTeamAgentSeenCommentId(self::COMMENT_ID);
		$this->session->setTeamAgentReplyRoomToken(self::ROOM_TOKEN);
		$this->session->setTeamAgentReplyMessageId(self::COMMENT_ID);

		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->sessionMapper->method('getTeamAgentSessionByExplanationMessage')->willReturn($this->session);

		$this->chatService = $this->createMock(ChatService::class);

		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => str_replace('%s', (string)($parameters[0] ?? ''), $text)
		);

		// by default the team agent is registered and the requester has the access to it
		$this->teamAgentsService = $this->createMock(TeamAgentsService::class);
		$teamAgent = new TeamAgent();
		$teamAgent->setId(1);
		$teamAgent->setUserId(self::TEAM_AGENT_USER_ID);
		$this->teamAgentsService->method('getTeamAgentByUserId')->willReturn($teamAgent);
		$this->teamAgentsService->method('canUserAccessTeamAgent')->willReturn(true);
		// the handlers check the access through the composed method
		$this->teamAgentsService->method('canRequesterAccessTeamAgent')->willReturn(true);
		$this->userManager = $this->createMock(IUserManager::class);
		$humanUser = $this->createMock(IUser::class);
		$humanUser->method('getUID')->willReturn(self::HUMAN_USER_ID);
		$this->userManager->method('get')
			->willReturnCallback(static fn (string $userId): ?IUser => $userId === self::HUMAN_USER_ID ? $humanUser : null);

		$this->service = $this->rebuildService();
	}

	private function getRoom(): \OCA\Talk\Room {
		/** @var \OCA\Talk\Room&MockObject $room */
		$room = $this->createMock(\OCA\Talk\Room::class);
		$room->method('getToken')->willReturn(self::ROOM_TOKEN);
		return $room;
	}

	private function getComment(): IComment&MockObject {
		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn(self::COMMENT_ID);
		return $comment;
	}

	/**
	 * (Re-)build the service from the current mocks.
	 */
	private function rebuildService(?SessionMapper $sessionMapper = null, ?\OCP\IDBConnection $db = null): TeamAgentTalkService {
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($this->l10n);
		return new TeamAgentTalkService(
			$this->userManager,
			$this->teamAgentsService,
			$this->chatService,
			$sessionMapper ?? $this->sessionMapper,
			$this->urlGenerator,
			$this->l10n,
			$this->createMock(AgencyActionService::class),
			$this->createMock(TeamAgentTalkFileService::class),
			$this->createMock(TaskProcessingService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IConfig::class),
			$l10nFactory,
			$this->createMock(ISetupManager::class),
			$this->createMock(\OCP\IDateTimeZone::class),
			$db ?? $this->createMock(\OCP\IDBConnection::class),
		);
	}

	/**
	 * Replace the team agents service mock by one on which the requester
	 * has lost the access to the team agent.
	 */
	private function denyTeamAgentAccess(): void {
		$teamAgent = new TeamAgent();
		$teamAgent->setId(1);
		$teamAgent->setUserId(self::TEAM_AGENT_USER_ID);
		$this->teamAgentsService = $this->createMock(TeamAgentsService::class);
		$this->teamAgentsService->method('getTeamAgentByUserId')->willReturn($teamAgent);
		$this->teamAgentsService->method('canUserAccessTeamAgent')->willReturn(false);
		// the handlers check the access through the composed method
		$this->teamAgentsService->method('canRequesterAccessTeamAgent')->willReturn(false);
	}

	/**
	 * A ⏹️ reaction of the requester on the pending "generating an answer"
	 * explanation message stops the generation: the pending task is
	 * cancelled, the stop reactions are cleaned up, the explanation tracking
	 * is cleared and the message is forgotten so no late answer can be
	 * applied to it.
	 */
	public function testStopReactionCancelsTheRunningGeneration(): void {
		$this->chatService->method('cancelPendingGenerationTasks')
			->with(self::TEAM_AGENT_USER_ID, self::SESSION_ID)
			->willReturn(2);
		$this->sessionMapper->expects($this->atLeast(1))->method('update');

		$this->service->handleStopReaction(self::HUMAN_USER_ID, $this->getRoom(), $this->getComment());

		$this->assertNull($this->session->getTeamAgentSeenRoomToken());
		$this->assertNull($this->session->getTeamAgentSeenCommentId());
		$this->assertNull($this->session->getTeamAgentReplyRoomToken());
		$this->assertNull($this->session->getTeamAgentReplyMessageId());
	}

	/**
	 * Stopping the confirmation follow-up of a scheduled task run ends the run:
	 * leftover pending actions would make the scheduler skip all the next runs.
	 */
	public function testStopReactionEndsTheScheduledTaskRun(): void {
		$this->setAssignmentWithPendingActions();
		$this->chatService->method('cancelPendingGenerationTasks')->willReturn(1);

		$this->service->handleStopReaction(self::HUMAN_USER_ID, $this->getRoom(), $this->getComment());

		$this->assertNull($this->session->getAgencyPendingActions());
		$this->assertNull($this->session->getAgencyConversationToken());
	}

	/**
	 * When no generation was cancelled, the actions may still be answered or
	 * processed: they are kept.
	 */
	public function testIgnoredStopReactionKeepsThePendingActions(): void {
		$this->setAssignmentWithPendingActions();
		$this->chatService->method('cancelPendingGenerationTasks')->willReturn(0);

		$this->service->handleStopReaction(self::HUMAN_USER_ID, $this->getRoom(), $this->getComment());

		$this->assertSame('{"actions":[]}', $this->session->getAgencyPendingActions());
		$this->assertSame('token', $this->session->getAgencyConversationToken());
	}

	/**
	 * A normal chat session keeps its conversation when it is stopped: the next
	 * message goes on with it and drops the pending actions.
	 */
	public function testStopReactionKeepsTheConversationOfAChatSession(): void {
		$this->setAssignmentWithPendingActions();
		$this->session->setAssignmentId(null);
		$this->chatService->method('cancelPendingGenerationTasks')->willReturn(1);

		$this->service->handleStopReaction(self::HUMAN_USER_ID, $this->getRoom(), $this->getComment());

		$this->assertSame('token', $this->session->getAgencyConversationToken());
	}

	/**
	 * A failed confirmation follow-up ends the scheduled task run like a stopped
	 * one, also when no seen message is tracked.
	 */
	public function testGenerationFailureEndsTheScheduledTaskRun(): void {
		$this->setAssignmentWithPendingActions();
		$this->session->setTeamAgentSeenRoomToken(null);
		$this->session->setTeamAgentSeenCommentId(null);
		$this->sessionMapper->method('getUserSession')->willReturn($this->session);
		$this->sessionMapper->expects($this->once())->method('update');

		$this->service->markGenerationFailed(self::TEAM_AGENT_USER_ID, self::SESSION_ID);

		$this->assertNull($this->session->getAgencyPendingActions());
		$this->assertNull($this->session->getAgencyConversationToken());
	}

	private function setAssignmentWithPendingActions(): void {
		$this->session->setAssignmentId(7);
		$this->session->setAgencyConversationToken('token');
		$this->session->setAgencyPendingActions('{"actions":[]}');
	}

	/**
	 * When nothing is scheduled or running, the stop reaction is ignored so
	 * that a generation that just completed can still remove its ⏹️ stop
	 * button.
	 */
	public function testStopReactionIsIgnoredWhenNothingIsCancelled(): void {
		$this->chatService->method('cancelPendingGenerationTasks')->willReturn(0);
		$this->sessionMapper->expects($this->never())->method('update');

		$this->service->handleStopReaction(self::HUMAN_USER_ID, $this->getRoom(), $this->getComment());

		$this->assertSame(self::ROOM_TOKEN, $this->session->getTeamAgentSeenRoomToken());
		$this->assertSame(self::COMMENT_ID, $this->session->getTeamAgentSeenCommentId());
		$this->assertSame(self::ROOM_TOKEN, $this->session->getTeamAgentReplyRoomToken());
		$this->assertSame(self::COMMENT_ID, $this->session->getTeamAgentReplyMessageId());
	}

	/**
	 * Only the human user the team agent session is dedicated to may stop it:
	 * other members of a group room must not be able to cancel a generation.
	 */
	public function testStopReactionByAnotherUserIsIgnored(): void {
		$this->chatService->expects($this->never())->method('cancelPendingGenerationTasks');

		$this->service->handleStopReaction('another_user', $this->getRoom(), $this->getComment());

		$this->assertSame(self::ROOM_TOKEN, $this->session->getTeamAgentSeenRoomToken());
	}

	/**
	 * A requester who lost the access to the team agent (removed from the team agent
	 * access list) must not be able to stop the generation anymore.
	 */
	public function testStopReactionByRequesterWithoutTeamAgentAccessIsIgnored(): void {
		$this->denyTeamAgentAccess();
		$this->chatService->expects($this->never())->method('cancelPendingGenerationTasks');
		$service = $this->rebuildService();

		$service->handleStopReaction(self::HUMAN_USER_ID, $this->getRoom(), $this->getComment());

		$this->assertSame(self::ROOM_TOKEN, $this->session->getTeamAgentSeenRoomToken());
	}

	/**
	 * A concurrent request can create the team agent session for the same team agent,
	 * requester and origin room first: when it appears while the lock is
	 * held, it is used instead of creating a second one.
	 */
	public function testConcurrentSessionCreationFallsBackToTheExistingSession(): void {
		// a real entity: the getters of a database entity are magic (__call),
		// they cannot be configured on a mock
		$teamAgent = new TeamAgent();
		$teamAgent->setId(1);
		$teamAgent->setUserId(self::TEAM_AGENT_USER_ID);

		$existingSession = new Session();
		$existingSession->setId(99);
		$this->sessionMapper->method('getTeamAgentSession')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new DoesNotExistException('no session yet')),
				$existingSession,
			);
		$this->sessionMapper->expects($this->once())
			->method('lockTeamAgentSessionsForRequester')
			->with(self::TEAM_AGENT_USER_ID, self::HUMAN_USER_ID);
		// the team agent row is locked first: the row lock serializes the
		// get-or-create even when no session exists yet
		$this->teamAgentsService->expects($this->once())
			->method('lockTeamAgentRow')
			->with(self::TEAM_AGENT_USER_ID);
		$this->chatService->expects($this->never())->method('createChatSession');

		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'getOrCreateTeamAgentSession');
		$session = $method->invoke($this->service, self::HUMAN_USER_ID, $teamAgent, 'Room name', self::ROOM_TOKEN);

		$this->assertSame(99, $session->getId());
		$this->assertNull($session->getRoomToken(), 'the fallback session is returned as it is');
	}

	/**
	 * The listener also fires for system messages (calls, joins, reactions, ...).
	 * Those never trigger a team agent, so they must not even trigger the team agent
	 * lookup of the author, whatever the author is.
	 */
	public function testUnhandledSystemMessageVerbDoesNotTriggerTheTeamAgentLookup(): void {
		$this->teamAgentsService->expects($this->never())->method('getTeamAgentByUserId');
		$this->chatService->expects($this->never())->method('createMessage');
		$this->sessionMapper->expects($this->never())->method('update');

		$comment = $this->getComment();
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getActorId')->willReturn(self::HUMAN_USER_ID);
		$comment->method('getVerb')->willReturn('join');

		$this->service->handleIncomingTalkMessage($this->getRoom(), $comment);
	}

	/**
	 * A blank personality must not replace the admin instructions with an
	 * empty system prompt: without a personality, the session falls back to
	 * the admin-configured user instructions.
	 */
	public function testTeamAgentSessionWithoutPersonalityUsesTheAdminInstructions(): void {
		$teamAgent = new TeamAgent();
		$teamAgent->setId(1);
		$teamAgent->setUserId(self::TEAM_AGENT_USER_ID);
		$teamAgent->setPersonality('');

		$newSession = new Session();
		$newSession->setId(100);
		$this->sessionMapper->method('getTeamAgentSession')
			->willThrowException(new DoesNotExistException('no session yet'));
		$systemPrompt = 'unset';
		$this->chatService->expects($this->once())
			->method('createChatSession')
			->willReturnCallback(static function (?string $userId, ?int $timestamp, ?string $title, string $context, ?string $systemPromptArg, ?string $requesterUserId, ?string $roomToken) use ($newSession, &$systemPrompt): Session {
				$systemPrompt = $systemPromptArg;
				return $newSession;
			});

		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'getOrCreateTeamAgentSession');
		$method->invoke($this->service, self::HUMAN_USER_ID, $teamAgent, 'Room name', self::ROOM_TOKEN);

		$this->assertNull($systemPrompt);
	}

	public function testTeamAgentSessionIsCreatedWithTheTeamAgentPersonality(): void {
		$teamAgent = new TeamAgent();
		$teamAgent->setId(1);
		$teamAgent->setUserId(self::TEAM_AGENT_USER_ID);
		$teamAgent->setPersonality('Be nice.');

		$newSession = new Session();
		$newSession->setId(100);
		$this->sessionMapper->method('getTeamAgentSession')
			->willThrowException(new DoesNotExistException('no session yet'));
		$systemPrompt = null;
		$this->chatService->expects($this->once())
			->method('createChatSession')
			->willReturnCallback(static function (?string $userId, ?int $timestamp, ?string $title, string $context, ?string $systemPromptArg, ?string $requesterUserId, ?string $roomToken) use ($newSession, &$systemPrompt): Session {
				$systemPrompt = $systemPromptArg;
				return $newSession;
			});

		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'getOrCreateTeamAgentSession');
		$method->invoke($this->service, self::HUMAN_USER_ID, $teamAgent, 'Room name', self::ROOM_TOKEN);

		$this->assertSame('Be nice.', $systemPrompt);
	}

	public function testTeamAgentSessionIsCreatedInsideTheLockWithItsRoom(): void {
		$teamAgent = new TeamAgent();
		$teamAgent->setId(1);
		$teamAgent->setUserId(self::TEAM_AGENT_USER_ID);

		$newSession = new Session();
		$newSession->setId(100);
		$this->sessionMapper->method('getTeamAgentSession')
			->willThrowException(new DoesNotExistException('no session yet'));
		$lockSequence = [];
		$this->sessionMapper->expects($this->once())
			->method('lockTeamAgentSessionsForRequester')
			->willReturnCallback(static function () use (&$lockSequence): void {
				$lockSequence[] = 'lock';
			});
		$this->teamAgentsService->expects($this->once())
			->method('lockTeamAgentRow')
			->with(self::TEAM_AGENT_USER_ID);
		$this->chatService->expects($this->once())
			->method('createChatSession')
			->with(
				self::TEAM_AGENT_USER_ID,
				null,
				'team_agent_user - Room name',
				'',
				null,
				self::HUMAN_USER_ID,
				self::ROOM_TOKEN,
			)
			->willReturnCallback(static function () use (&$lockSequence, $newSession): Session {
				$lockSequence[] = 'create';
				return $newSession;
			});
		$db = $this->createMock(\OCP\IDBConnection::class);
		$db->expects($this->once())->method('commit');

		$service = $this->rebuildService(null, $db);
		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'getOrCreateTeamAgentSession');
		$session = $method->invoke($service, self::HUMAN_USER_ID, $teamAgent, 'Room name', self::ROOM_TOKEN);

		$this->assertSame(100, $session->getId());
		$this->assertSame(['lock', 'create'], $lockSequence, 'the lock is taken before the insert');
	}

	public function testStopReactionOnUnhandledMessageIsIgnored(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('getTeamAgentSessionByExplanationMessage')
			->willThrowException(new DoesNotExistException('no session handles this message'));
		$this->chatService->expects($this->never())->method('cancelPendingGenerationTasks');

		$service = $this->rebuildService($sessionMapper);

		$service->handleStopReaction(self::HUMAN_USER_ID, $this->getRoom(), $this->getComment());
	}

	/**
	 * A 👍/👎 reaction of the requester on the pending confirmation message
	 * schedules the confirmation follow-up: the team agent's own thumbs are
	 * removed, the confirmation is marked as being processed by clearing its
	 * tracking and the answer generation is scheduled with the confirmation
	 * flag.
	 */
	public function testConfirmationReactionSchedulesTheConfirmationFollowUp(): void {
		$this->session->setAgencyConfirmationRoomToken(self::ROOM_TOKEN);
		$this->session->setAgencyConfirmationCommentId(self::COMMENT_ID);

		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('getSessionById')->willReturn($this->session);
		$sessionMapper->expects($this->once())->method('update');
		$service = $this->rebuildService($sessionMapper);

		$this->chatService->expects($this->once())
			->method('scheduleMessageGeneration')
			->with(self::TEAM_AGENT_USER_ID, self::SESSION_ID, 1, $this->anything(), cancelRunningTask: true);

		$service->handleConfirmationReaction(
			self::HUMAN_USER_ID,
			self::SESSION_ID,
			self::COMMENT_ID,
			TeamAgentTalkService::REACTION_APPROVE,
			$this->getRoom(),
		);

		$this->assertNull($this->session->getAgencyConfirmationRoomToken());
		$this->assertNull($this->session->getAgencyConfirmationCommentId());
	}

	/**
	 * When the confirmation tracking was already cleared (the confirmation
	 * was superseded or implicitly answered by a new message), a 👍/👎
	 * re-added on the stale confirmation message is ignored: the actions
	 * were invalidated, no follow-up generation may be triggered.
	 */
	public function testStaleConfirmationReactionIsIgnored(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('getSessionById')->willReturn($this->session);
		$sessionMapper->expects($this->never())->method('update');
		$service = $this->rebuildService($sessionMapper);

		$this->chatService->expects($this->never())->method('scheduleMessageGeneration');

		$service->handleConfirmationReaction(
			self::HUMAN_USER_ID,
			self::SESSION_ID,
			self::COMMENT_ID,
			TeamAgentTalkService::REACTION_APPROVE,
			$this->getRoom(),
		);
	}

	/**
	 * A 👍/👎 reaction on a message that is not the confirmation currently
	 * tracked by the session is ignored.
	 */
	public function testConfirmationReactionOnAnotherMessageIsIgnored(): void {
		$this->session->setAgencyConfirmationRoomToken(self::ROOM_TOKEN);
		$this->session->setAgencyConfirmationCommentId(999);

		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('getSessionById')->willReturn($this->session);
		$sessionMapper->expects($this->never())->method('update');
		$service = $this->rebuildService($sessionMapper);

		$this->chatService->expects($this->never())->method('scheduleMessageGeneration');

		$service->handleConfirmationReaction(
			self::HUMAN_USER_ID,
			self::SESSION_ID,
			self::COMMENT_ID,
			TeamAgentTalkService::REACTION_APPROVE,
			$this->getRoom(),
		);

		$this->assertSame(999, $this->session->getAgencyConfirmationCommentId());
	}

	/**
	 * A requester who lost the access to the team agent (removed from the team agent
	 * access list) must not be able to approve a pending sensitive action:
	 * it would run with the team agent user's rights.
	 */
	public function testConfirmationReactionByRequesterWithoutTeamAgentAccessIsIgnored(): void {
		$this->session->setAgencyConfirmationRoomToken(self::ROOM_TOKEN);
		$this->session->setAgencyConfirmationCommentId(self::COMMENT_ID);
		$this->denyTeamAgentAccess();

		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('getSessionById')->willReturn($this->session);
		$sessionMapper->expects($this->never())->method('update');
		$service = $this->rebuildService($sessionMapper);

		$this->chatService->expects($this->never())->method('scheduleMessageGeneration');

		$service->handleConfirmationReaction(
			self::HUMAN_USER_ID,
			self::SESSION_ID,
			self::COMMENT_ID,
			TeamAgentTalkService::REACTION_APPROVE,
			$this->getRoom(),
		);

		$this->assertSame(self::COMMENT_ID, $this->session->getAgencyConfirmationCommentId());
	}

	/**
	 * A message written in the Talk thread of a scheduled task is not answered:
	 * the thread only carries the results of the runs. Nothing is generated
	 * and nothing is stored; the notice is posted as a reply (not asserted
	 * here, like the other Talk postings).
	 */
	public function testMessagesInTheScheduledTaskThreadAreNotAnswered(): void {
		$teamAgentsService = $this->createMock(TeamAgentsService::class);
		$teamAgent = new TeamAgent();
		$teamAgent->setId(8);
		$teamAgent->setUserId(self::TEAM_AGENT_USER_ID);
		$teamAgentsService->method('getTeamAgentByUserId')
			->willReturnCallback(static fn (string $userId): ?TeamAgent => $userId === self::TEAM_AGENT_USER_ID ? $teamAgent : null);
		$teamAgentsService->method('canUserAccessTeamAgent')->willReturn(true);

		// only the human user is resolvable: the posting of the notice
		// (and the read marker) bail out early, without touching Talk
		$userManager = $this->createMock(IUserManager::class);
		$humanUser = $this->createMock(IUser::class);
		$humanUser->method('getUID')->willReturn(self::HUMAN_USER_ID);
		$userManager->method('get')
			->willReturnCallback(static fn (string $userId): ?IUser => $userId === self::HUMAN_USER_ID ? $humanUser : null);

		$session = new Session();
		$session->setId(self::SESSION_ID);
		$session->setUserId(self::TEAM_AGENT_USER_ID);
		$session->setRequesterUserId(self::HUMAN_USER_ID);
		$session->setAssignmentId(9);
		$session->setThreadId(1000);

		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->expects($this->once())
			->method('getTeamAgentSessionByThread')
			->with(self::TEAM_AGENT_USER_ID, 1000)
			->willReturn($session);
		$sessionMapper->expects($this->never())->method('update');

		$chatService = $this->createMock(ChatService::class);
		$chatService->expects($this->never())->method('createMessage');
		$chatService->expects($this->never())->method('scheduleMessageGeneration');

		$service = new TeamAgentTalkService(
			$userManager,
			$teamAgentsService,
			$chatService,
			$sessionMapper,
			$this->urlGenerator,
			$this->l10n,
			$this->createMock(AgencyActionService::class),
			$this->createMock(TeamAgentTalkFileService::class),
			$this->createMock(TaskProcessingService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IConfig::class),
			$this->createMock(IFactory::class),
			$this->createMock(ISetupManager::class),
			$this->createMock(\OCP\IDateTimeZone::class),
			$this->createMock(\OCP\IDBConnection::class),
		);

		$room = $this->createMock(\OCA\Talk\Room::class);
		$room->method('getType')->willReturn(\OCA\Talk\Room::TYPE_ONE_TO_ONE);
		$room->method('getToken')->willReturn(self::ROOM_TOKEN);
		$room->method('getSecondParticipant')->willReturn(self::TEAM_AGENT_USER_ID);

		$comment = $this->createMock(IComment::class);
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getActorId')->willReturn(self::HUMAN_USER_ID);
		$comment->method('getVerb')->willReturn(\OCA\Talk\Chat\ChatManager::VERB_MESSAGE);
		$comment->method('getTopmostParentId')->willReturn('1000');
		$comment->method('getId')->willReturn(456);

		$service->handleIncomingTalkMessage($room, $comment);
	}

	/**
	 * When the tracked explanation message was already edited into another
	 * message (e.g. the "You stopped me." notice, processed from a session
	 * loaded before a stop reaction), a late answer of the stopped
	 * generation must neither overwrite the notice nor delete it: the answer
	 * is treated like an answer for a missing explanation instead.
	 */
	public function testAnswerDoesNotOverwriteTheStopNotice(): void {
		// like in the listener, the session was loaded before the stop
		// reaction was processed: it still carries the explanation tracking
		$room = $this->getRoom();
		$comment = $this->getComment();
		$comment->method('getVerb')->willReturn(\OCA\Talk\Chat\ChatManager::VERB_MESSAGE);
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getActorId')->willReturn(self::TEAM_AGENT_USER_ID);
		$comment->method('getMessage')->willReturn('🛑 _You stopped me._');

		// the editing path bails out: the tracked message is not the
		// explanation anymore, so no Talk message is edited or deleted
		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'isPendingGenerationExplanation');
		$this->assertFalse($method->invoke($this->service, $this->session, $comment));

		$explanation = $this->getComment();
		$explanation->method('getVerb')->willReturn(\OCA\Talk\Chat\ChatManager::VERB_MESSAGE);
		$explanation->method('getActorType')->willReturn('users');
		$explanation->method('getActorId')->willReturn(self::TEAM_AGENT_USER_ID);
		$explanation->method('getMessage')->willReturn('_I am generating an answer, you can interrupt me by clicking the ⏹️ reaction or by sending another message._');
		$this->assertTrue($method->invoke($this->service, $this->session, $explanation));
	}

	/**
	 * A completed generation closes the seen message: it is forgotten, so
	 * that no late answer can be applied to it.
	 */
	public function testGenerationCompletedClosesTheSeenMessage(): void {
		$this->sessionMapper->expects($this->once())->method('update');

		$this->service->markGenerationCompleted($this->session, true);

		$this->assertNull($this->session->getTeamAgentSeenRoomToken());
		$this->assertNull($this->session->getTeamAgentSeenCommentId());
	}

	/**
	 * When nothing could be posted, the generation is handled as a failure:
	 * the seen message is forgotten, so that no late answer can be applied
	 * to it.
	 */
	public function testGenerationFailureClearsTheSeenState(): void {
		$this->sessionMapper->expects($this->once())->method('update');

		$this->service->markGenerationCompleted($this->session, false);

		$this->assertNull($this->session->getTeamAgentSeenRoomToken());
		$this->assertNull($this->session->getTeamAgentSeenCommentId());
	}

	/**
	 * When the first posting attempt of a generated file fails, the
	 * filesystem of the team agent user is re-set up and the posting is retried:
	 * the task processing worker may have mounted the team agent home storage
	 * before it was registered in the database, leaving the freshly created
	 * conversation folder unresolvable ("Node does not exist").
	 */
	public function testGeneratedFilePostingIsRetriedAfterFilesystemReSetup(): void {
		[$userManager, $setupManager] = $this->createFilePostingMocks();
		$setupManager->expects($this->once())->method('tearDown');
		$setupManager->expects($this->once())->method('setupForUser');

		$service = $this->createFilePostingService($userManager, $setupManager);
		$service->expects($this->exactly(2))
			->method('doPostTeamAgentTalkFileMessage')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new NotFoundException('Node does not exist')),
				$this->createMock(IComment::class),
			);
		$this->assertNotNull($this->postGeneratedFile($service));
	}

	/**
	 * When the posting still fails after the filesystem was re-set up, the
	 * failure is reported, so that the caller can post a fallback text
	 * instead of silently dropping the generated file.
	 */
	public function testGeneratedFilePostingFailsAfterRetrying(): void {
		[$userManager, $setupManager] = $this->createFilePostingMocks();
		$setupManager->expects($this->once())->method('tearDown');
		$setupManager->expects($this->once())->method('setupForUser');

		$service = $this->createFilePostingService($userManager, $setupManager);
		$service->expects($this->exactly(2))
			->method('doPostTeamAgentTalkFileMessage')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new NotFoundException('Node does not exist')),
				$this->throwException(new NotFoundException('Node does not exist')),
			);

		$this->assertNull($this->postGeneratedFile($service));
	}

	/**
	 * A successful posting never touches the filesystem setup of the team agent
	 * user: the teardown would clear the mounts of the whole process.
	 */
	public function testGeneratedFilePostingSuccessSkipsTheFilesystemReSetup(): void {
		[$userManager, $setupManager] = $this->createFilePostingMocks();
		$setupManager->expects($this->never())->method('tearDown');

		$service = $this->createFilePostingService($userManager, $setupManager);
		$service->expects($this->once())->method('doPostTeamAgentTalkFileMessage')
			->willReturn($this->createMock(IComment::class));

		$this->assertNotNull($this->postGeneratedFile($service));
	}

	/**
	 * A reply that only delivers a file has no text to edit into the pending
	 * explanation: the explanation is deleted with its ⏹️ stop button.
	 */
	public function testFileOnlyReplyDeletesThePendingExplanation(): void {
		// Talk refuses to remove reactions of a deleted message: they go first
		$this->assertSame([
			self::TEAM_AGENT_USER_ID . ' ⏹️',
			self::HUMAN_USER_ID . ' ⏹️',
			'delete ' . self::COMMENT_ID,
		], $this->postFileOnlyReply());
		$this->assertNull($this->session->getTeamAgentReplyMessageId());
		$this->assertNull($this->session->getTeamAgentReplyRoomToken());
	}

	/**
	 * A newer message turned the explanation into a notice while the file was
	 * being posted: the tracking now belongs to the new turn, it is kept.
	 */
	public function testFileOnlyReplyOfASupersededTurnKeepsTheTracking(): void {
		$this->assertSame([], $this->postFileOnlyReply('✋ _You interrupted me._'));
		$this->assertSame(self::COMMENT_ID, $this->session->getTeamAgentReplyMessageId());
		$this->assertSame(self::ROOM_TOKEN, $this->session->getTeamAgentReplyRoomToken());
	}

	/**
	 * @param string|null $trackedMessage The content of the tracked message, null for the pending explanation
	 * @return list<string> The removed reactions and deleted messages, in order
	 */
	private function postFileOnlyReply(?string $trackedMessage = null): array {
		[$userManager, $setupManager] = $this->createFilePostingMocks();
		$service = $this->createFilePostingService($userManager, $setupManager);
		$service->method('doPostTeamAgentTalkFileMessage')->willReturn($this->createMock(IComment::class));

		$room = $this->getRoom();
		$room->method('getType')->willReturn(\OCA\Talk\Room::TYPE_ONE_TO_ONE);
		$talkManager = $this->createMock(\OCA\Talk\Manager::class);
		$talkManager->method('getOne2OneRoom')->willReturn($room);
		$talkManager->method('getRoomByToken')->willReturn($room);
		$this->overwriteService(\OCA\Talk\Manager::class, $talkManager);
		$this->overwriteService(\OCA\Talk\Service\ParticipantService::class, $this->createMock(\OCA\Talk\Service\ParticipantService::class));

		$content = new \ReflectionMethod(TeamAgentTalkService::class, 'getGenerationExplanationContent');
		$explanation = $this->getComment();
		$explanation->method('getVerb')->willReturn(\OCA\Talk\Chat\ChatManager::VERB_MESSAGE);
		$explanation->method('getActorType')->willReturn('users');
		$explanation->method('getActorId')->willReturn(self::TEAM_AGENT_USER_ID);
		$explanation->method('getMessage')->willReturn($trackedMessage ?? $content->invoke($service, self::HUMAN_USER_ID));

		$calls = [];
		$reactionManager = $this->createMock(\OCA\Talk\Chat\ReactionManager::class);
		$reactionManager->method('deleteReactionMessage')
			->willReturnCallback(function (\OCA\Talk\Room $chat, string $actorType, string $actorId, string $actorDisplayName, int $messageId, string $reaction) use (&$calls): IComment {
				$calls[] = $actorId . ' ' . $reaction;
				return $this->createMock(IComment::class);
			});
		$this->overwriteService(\OCA\Talk\Chat\ReactionManager::class, $reactionManager);
		$chatManager = $this->createMock(\OCA\Talk\Chat\ChatManager::class);
		$chatManager->method('getComment')->willReturn($explanation);
		$chatManager->method('deleteMessage')
			->willReturnCallback(static function (\OCA\Talk\Room $chat, IComment $comment) use (&$calls): IComment {
				$calls[] = 'delete ' . $comment->getId();
				return $comment;
			});
		$this->overwriteService(\OCA\Talk\Chat\ChatManager::class, $chatManager);

		$service->postTeamAgentTalkReply($this->session, '', null, outputFileIds: [77]);
		return $calls;
	}

	private function createFilePostingMocks(): array {
		$setupManager = $this->createMock(ISetupManager::class);
		$userManager = $this->createMock(IUserManager::class);
		$teamAgentUser = $this->createMock(IUser::class);
		$teamAgentUser->method('getUID')->willReturn(self::TEAM_AGENT_USER_ID);
		$userManager->method('get')->willReturn($teamAgentUser);
		return [$userManager, $setupManager];
	}

	private function createFilePostingService(IUserManager $userManager, ISetupManager $setupManager): TeamAgentTalkService {
		return $this->getMockBuilder(TeamAgentTalkService::class)
			->setConstructorArgs([
				$userManager,
				$this->createMock(TeamAgentsService::class),
				$this->createMock(ChatService::class),
				$this->createMock(SessionMapper::class),
				$this->createMock(IURLGenerator::class),
				$this->l10n,
				$this->createMock(AgencyActionService::class),
				$this->createMock(TeamAgentTalkFileService::class),
				$this->createMock(TaskProcessingService::class),
				$this->createMock(LoggerInterface::class),
				$this->createMock(IConfig::class),
				$this->createConfiguredMock(IFactory::class, ['get' => $this->l10n]),
				$setupManager,
				$this->createMock(\OCP\IDateTimeZone::class),
				$this->createMock(\OCP\IDBConnection::class),
			])
			->onlyMethods(['doPostTeamAgentTalkFileMessage'])
			->getMock();
	}

	private function postGeneratedFile(TeamAgentTalkService $service, int $fileId = 77, bool $asVoiceMessage = true): ?IComment {
		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'postTeamAgentTalkFileMessage');
		return $method->invoke($service, $this->getRoom(), $this->session, true, $fileId, $asVoiceMessage);
	}

	/**
	 * A multimodal answer can generate several files: each of them is shared
	 * to Talk, not only the first one, and the first posted share is the
	 * reply pointer of the turn when there is no text answer.
	 */
	public function testEveryGeneratedFileIsSharedToTalk(): void {
		[$userManager, $setupManager] = $this->createFilePostingMocks();
		$service = $this->createFilePostingService($userManager, $setupManager);

		$firstComment = $this->createMock(IComment::class);
		$postedFileIds = [];
		$service->expects($this->exactly(3))
			->method('doPostTeamAgentTalkFileMessage')
			->willReturnCallback(function ($room, $session, $threaded, $fileId) use (&$postedFileIds, $firstComment) {
				$postedFileIds[] = $fileId;
				return $fileId === 11 ? $firstComment : $this->createMock(IComment::class);
			});

		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'postGeneratedFileMessages');
		$result = $method->invoke($service, $this->getRoom(), $this->session, true, [11, 22, 33]);

		$this->assertSame([11, 22, 33], $postedFileIds);
		$this->assertSame($firstComment, $result);
	}

	/**
	 * When a file share fails, the remaining files are still posted, and the
	 * first successful share is the reply pointer.
	 */
	public function testFailedGeneratedFileShareDoesNotSkipTheRest(): void {
		[$userManager, $setupManager] = $this->createFilePostingMocks();
		$service = $this->createFilePostingService($userManager, $setupManager);

		$secondComment = $this->createMock(IComment::class);
		$postedFileIds = [];
		$service->expects($this->exactly(4))
			->method('doPostTeamAgentTalkFileMessage')
			->willReturnCallback(function ($room, $session, $threaded, $fileId) use (&$postedFileIds, $secondComment) {
				$postedFileIds[] = $fileId;
				if ($fileId === 11) {
					throw new NotFoundException('Node does not exist');
				}
				return $fileId === 22 ? $secondComment : $this->createMock(IComment::class);
			});
		// the failed share retries once after a filesystem re-setup
		$setupManager->expects($this->once())->method('tearDown');

		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'postGeneratedFileMessages');
		$result = $method->invoke($service, $this->getRoom(), $this->session, true, [11, 22, 33]);

		$this->assertSame([11, 11, 22, 33], $postedFileIds);
		$this->assertSame($secondComment, $result);
	}

	/**
	 * Like in a background job, there is no request route beforehand: while
	 * the team agent conversation folder is resolved, the request route is Talk's
	 * attachment endpoint, for which Talk posts no generic file_shared message
	 * for the folder-level room share, and the callback return value is passed
	 * through.
	 */
	public function testRunWithAttachmentFolderRouteSetsTheTalkAttachmentRoute(): void {
		$request = \OCP\Server::get(\OCP\IRequest::class);
		$request->setUrlParameters(['_route' => '']);

		$routeInside = null;
		$result = $this->runWithAttachmentFolderRoute(function () use (&$routeInside, $request) {
			$routeInside = $request->getParam('_route');
			return 'result';
		});

		$this->assertSame('result', $result);
		$this->assertSame('ocs.spreed.chat.postattachmenttoroom', $routeInside);
	}

	/**
	 * The request parameters cannot be removed again: a former empty route
	 * value is restored, which is handled like no route by the route checks
	 * of Talk's system message listener.
	 */
	public function testRunWithAttachmentFolderRouteRestoresAnEmptyRoute(): void {
		$request = \OCP\Server::get(\OCP\IRequest::class);
		$request->setUrlParameters(['_route' => '']);

		$this->runWithAttachmentFolderRoute(static function (): void {
		});

		$this->assertSame('', $request->getParam('_route'));
	}

	/**
	 * A request route that existed before the folder resolution is restored,
	 * so that later share events of the same process are handled with the
	 * original route semantics.
	 */
	public function testRunWithAttachmentFolderRouteRestoresTheFormerRoute(): void {
		$request = \OCP\Server::get(\OCP\IRequest::class);
		$request->setUrlParameters(['_route' => 'my.route']);

		$routeInside = null;
		$this->runWithAttachmentFolderRoute(function () use (&$routeInside, $request): void {
			$routeInside = $request->getParam('_route');
		});

		$this->assertSame('ocs.spreed.chat.postattachmenttoroom', $routeInside);
		$this->assertSame('my.route', $request->getParam('_route'));
	}

	/**
	 * The pointer message content mentions the requester and links to the
	 * answer in the 1-1 conversation, with the thread context when the
	 * answer is threaded: it is needed to open the message, like in Talk's
	 * notification links.
	 */
	public function testRoomPointerContentWithThread(): void {
		$link = 'https://nextcloud.local/call/room-token?threadId=42';
		$this->urlGenerator->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('spreed.Page.showCall', [
				'token' => self::ROOM_TOKEN,
				'_fragment' => 'message_' . self::COMMENT_ID,
				'threadId' => 42,
			])
			->willReturn($link);

		$answerComment = $this->getComment();
		$answerComment->method('getMetaData')->willReturn([
			\OCA\Talk\Model\Message::METADATA_THREAD_ID => 42,
		]);

		$content = $this->invokeRoomPointerContent($answerComment);

		$this->assertSame(
			'@"' . self::HUMAN_USER_ID . '" I answered to you in [our private conversation](' . $link . ')',
			$content
		);
	}

	/**
	 * An answer posted outside a Talk thread links without thread context.
	 */
	public function testRoomPointerContentWithoutThread(): void {
		$link = 'https://nextcloud.local/call/room-token';
		$this->urlGenerator->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('spreed.Page.showCall', [
				'token' => self::ROOM_TOKEN,
				'_fragment' => 'message_' . self::COMMENT_ID,
			])
			->willReturn($link);

		$answerComment = $this->getComment();
		$answerComment->method('getMetaData')->willReturn([]);

		$content = $this->invokeRoomPointerContent($answerComment);

		$this->assertSame(
			'@"' . self::HUMAN_USER_ID . '" I answered to you in [our private conversation](' . $link . ')',
			$content
		);
	}

	/**
	 * A file share answer carries no thread metadata: when it was posted in
	 * the session thread, the pointer link selects the thread through the
	 * comment's parent anchor.
	 */
	public function testRoomPointerContentWithShareInThread(): void {
		$link = 'https://nextcloud.local/call/room-token?threadId=99';
		$this->urlGenerator->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('spreed.Page.showCall', [
				'token' => self::ROOM_TOKEN,
				'_fragment' => 'message_' . self::COMMENT_ID,
				'threadId' => 99,
			])
			->willReturn($link);

		$answerComment = $this->getComment();
		$answerComment->method('getMetaData')->willReturn([]);
		$answerComment->method('getTopmostParentId')->willReturn('99');

		$content = $this->invokeRoomPointerContent($answerComment);

		$this->assertSame(
			'@"' . self::HUMAN_USER_ID . '" I answered to you in [our private conversation](' . $link . ')',
			$content
		);
	}

	/**
	 * A file share answer that is the root of the session thread carries no
	 * thread metadata either: the pointer link selects the thread the
	 * session remembers, so the files that joined it are not hidden.
	 */
	public function testRoomPointerContentWithShareThreadRoot(): void {
		$link = 'https://nextcloud.local/call/room-token?threadId=' . self::COMMENT_ID;
		$this->urlGenerator->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('spreed.Page.showCall', [
				'token' => self::ROOM_TOKEN,
				'_fragment' => 'message_' . self::COMMENT_ID,
				'threadId' => self::COMMENT_ID,
			])
			->willReturn($link);

		$answerComment = $this->getComment();
		$answerComment->method('getMetaData')->willReturn([]);
		$answerComment->method('getTopmostParentId')->willReturn('0');
		$this->session->setThreadId(self::COMMENT_ID);

		$content = $this->invokeRoomPointerContent($answerComment, $this->session);

		$this->assertSame(
			'@"' . self::HUMAN_USER_ID . '" I answered to you in [our private conversation](' . $link . ')',
			$content
		);
	}

	private function invokeRoomPointerContent(IComment $answerComment, ?Session $session = null): string {
		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'getRoomPointerContent');
		return $method->invoke($this->service, $this->getRoom(), $answerComment, self::HUMAN_USER_ID, $session);
	}

	private function runWithAttachmentFolderRoute(callable $callback) {
		$method = new \ReflectionMethod(TeamAgentTalkService::class, 'runWithAttachmentFolderRoute');
		return $method->invoke($this->service, $callback);
	}
}
