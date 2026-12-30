<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\BackgroundJob\RunAssignmentsJob;
use OCA\Assistant\Db\Assignment;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\TeamAgentsService;
use OCA\Assistant\Service\TeamAgentTalkService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\TaskProcessing\Exception\NotFoundException as TaskNotFoundException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\ContextAgentInteraction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * The requester of scheduled tasks ordered through a team agent in Talk is
 * recorded on the assignments at creation time: the team agent run passes the id
 * of the TaskProcessing task it runs in as originTaskId and the requester is
 * resolved from the matching team agent session, together with the Talk thread
 * that carries the run results.
 */
class AssignmentsServiceTest extends TestCase {
	// 2026-01-01T00:00:00Z
	private const STARTS_AT = 1767225600;

	private const TEAM_AGENT_USER_ID = 'team_agent_user';
	private const REQUESTER_USER_ID = 'alice';
	private const ROOM_TOKEN = 'room-token';
	private const THREAD_ID = 777;
	private const SESSION_ID = 42;

	private AssignmentMapper&MockObject $assignmentMapper;
	private SessionMapper&MockObject $sessionMapper;
	private ChatService&MockObject $chatService;
	private TeamAgentTalkService&MockObject $teamAgentTalkService;
	private IJobList&MockObject $jobList;
	private IDBConnection&MockObject $db;
	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private TeamAgentsService&MockObject $teamAgentsService;
	private AssignmentsService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->assignmentMapper = $this->createMock(AssignmentMapper::class);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->chatService = $this->createMock(ChatService::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->teamAgentTalkService = $this->createMock(TeamAgentTalkService::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->teamAgentsService = $this->createMock(TeamAgentsService::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => str_replace('%s', (string)($parameters[0] ?? ''), $text)
		);
		$this->teamAgentTalkService->method('getUserL10n')->willReturn($l10n);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new \DateTimeImmutable('2026-01-01T00:00:00Z'));

		$this->service = new AssignmentsService(
			$this->assignmentMapper,
			$this->sessionMapper,
			$this->chatService,
			$this->teamAgentTalkService,
			$timeFactory,
			$this->createMock(LoggerInterface::class),
			$this->jobList,
			$this->createMock(IDateTimeZone::class),
			$this->createMock(IUserManager::class),
			$this->db,
			$this->taskProcessingManager,
			$this->teamAgentsService,
		);
	}

	public static function dataInvalidTitle(): array {
		return [
			['', 'The title must not be empty'],
			[" \t\n", 'The title must not be empty'],
			[str_repeat('ä', 257), 'The title must be at most 256 characters'],
		];
	}

	#[DataProvider('dataInvalidTitle')]
	public function testCreateRejectsInvalidTitle(string $title, string $error): void {
		$this->assignmentMapper->expects(self::never())->method('insert');
		$this->chatService->expects(self::never())->method('createChatSession');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage($error);
		$this->create($title);
	}

	/**
	 * @return array{assignment: Assignment, sessionId: int}
	 */
	private function create(string $title): array {
		return $this->service->createAssignment('alice', $title, 'say hi', self::STARTS_AT, 'FREQ=DAILY', 'UTC');
	}

	private static function session(int $id): Session {
		$session = new Session();
		$session->setId($id);
		return $session;
	}

	public function testCreateStoresAllInOneTransaction(): void {
		$this->assignmentMapper->expects(self::once())->method('insert')
			->willReturnCallback(static function (Assignment $assignment): Assignment {
				$assignment->setId(1);
				return $assignment;
			});
		$this->chatService->expects(self::once())->method('createChatSession')
			->with('alice', null, 'Daily news', '', null, null, null)
			->willReturn(self::session(10));
		$this->sessionMapper->expects(self::once())->method('update')
			->with(self::callback(static fn (Session $session): bool => $session->getAssignmentId() === 1))
			->willReturnArgument(0);
		$this->jobList->method('has')->willReturn(false);
		$this->jobList->expects(self::once())->method('add')->with(RunAssignmentsJob::class, ['userId' => 'alice']);
		$this->db->expects(self::once())->method('beginTransaction');
		$this->db->expects(self::once())->method('commit');
		$this->db->expects(self::never())->method('rollBack');

		$result = $this->create('Daily news');

		self::assertSame(1, $result['assignment']->getId());
		self::assertSame(10, $result['sessionId']);
	}

	public function testCreateAcceptsTitleOfMaxLength(): void {
		$title = str_repeat('ä', 256);
		$this->assignmentMapper->method('insert')->willReturnArgument(0);
		$this->chatService->expects(self::once())->method('createChatSession')
			->with('alice', null, $title)
			->willReturn(self::session(10));

		$result = $this->create($title);

		self::assertSame(10, $result['sessionId']);
	}

	public function testCreateTrimsTitle(): void {
		$this->assignmentMapper->method('insert')->willReturnArgument(0);
		$this->chatService->expects(self::once())->method('createChatSession')
			->with('alice', null, 'Daily news')
			->willReturn(self::session(10));

		$this->create(" Daily news \n");
	}

	public function testCreateRollsBackWhenSessionIsNotCreated(): void {
		$this->assignmentMapper->method('insert')->willReturnArgument(0);
		$this->chatService->method('createChatSession')->willThrowException(new InternalException());
		$this->expectRollBack();

		$this->expectException(InternalException::class);
		$this->create('Daily news');
	}

	public function testCreateRollsBackWhenSessionIsNotLinked(): void {
		$this->assignmentMapper->method('insert')->willReturnArgument(0);
		$this->chatService->method('createChatSession')->willReturn(self::session(10));
		$this->sessionMapper->method('update')->willThrowException(new Exception('db error'));
		$this->expectRollBack();

		$this->expectException(InternalException::class);
		$this->create('Daily news');
	}

	private function expectRollBack(): void {
		$this->jobList->expects(self::never())->method('add');
		$this->db->expects(self::once())->method('beginTransaction');
		$this->db->expects(self::never())->method('commit');
		$this->db->expects(self::once())->method('rollBack');
	}

	private function makeSession(): Session {
		$session = new Session();
		$session->setId(self::SESSION_ID);
		$session->setUserId(self::TEAM_AGENT_USER_ID);
		$session->setRequesterUserId(self::REQUESTER_USER_ID);
		$session->setRoomToken(self::ROOM_TOKEN);
		return $session;
	}

	private function makeAssignment(int $id): Assignment {
		$assignment = new Assignment();
		$assignment->setId($id);
		$assignment->setUserId(self::TEAM_AGENT_USER_ID);
		$assignment->setPrompt('Make the report');
		$assignment->setRecurrence('');
		$assignment->setTimezone('UTC');
		return $assignment;
	}

	private function assignmentWithRequester(int $id): Assignment {
		$assignment = $this->makeAssignment($id);
		$assignment->setRequesterUserId(self::REQUESTER_USER_ID);
		$assignment->setTalkThreadId(self::THREAD_ID);
		return $assignment;
	}

	private function makeOriginTask(string $userId, ?string $customId, array $input = []): Task {
		$task = new Task(
			ContextAgentInteraction::ID,
			$input,
			'assistant:chatty-llm',
			$userId,
			$customId,
		);
		$task->setId(1234);
		return $task;
	}

	/**
	 * The origin task of a chat interaction carries the session id in its
	 * custom id: the requester of the matching team agent session is stamped on the
	 * new assignment.
	 */
	public function testCreateAssignmentWithOriginTaskStoresTheRequester(): void {
		$this->taskProcessingManager->method('getTask')
			->with(1234)
			->willReturn($this->makeOriginTask(self::TEAM_AGENT_USER_ID, 'chatty-llm:' . self::SESSION_ID));
		$this->sessionMapper->method('getUserSession')
			->with(self::TEAM_AGENT_USER_ID, self::SESSION_ID)
			->willReturn($this->makeSession());

		$inserted = null;
		$this->assignmentMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Assignment $assignment) use (&$inserted): Assignment {
				$assignment->setId(5);
				$inserted = $assignment;
				return $assignment;
			});
		$this->chatService->expects($this->once())
			->method('createChatSession')
			->with(
				self::TEAM_AGENT_USER_ID,
				null,
				'title',
				'',
				null,
				self::REQUESTER_USER_ID,
				null,
			)
			->willReturn(self::session(11));

		$this->service->createAssignment(self::TEAM_AGENT_USER_ID, 'title', 'prompt', 1730000000, '', 'UTC', false, 1234);

		$this->assertNotNull($inserted);
		$this->assertSame(self::REQUESTER_USER_ID, $inserted->getRequesterUserId());
	}

	/**
	 * Voice interactions run as an agency sub-task without a custom id: the
	 * conversation token in its input identifies the team agent session.
	 */
	public function testCreateAssignmentWithVoiceOriginTaskResolvesTheSessionByToken(): void {
		$conversationToken = 'the-conversation-token';
		$this->taskProcessingManager->method('getTask')
			->with(1234)
			->willReturn($this->makeOriginTask(self::TEAM_AGENT_USER_ID, null, ['conversation_token' => $conversationToken]));
		$this->sessionMapper->method('getTeamAgentSessionByAgencyConversationToken')
			->with(self::TEAM_AGENT_USER_ID, $conversationToken)
			->willReturn($this->makeSession());
		$this->sessionMapper->method('getUserSession')
			->with(self::TEAM_AGENT_USER_ID, self::SESSION_ID)
			->willReturn($this->makeSession());

		$inserted = null;
		$this->assignmentMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Assignment $assignment) use (&$inserted): Assignment {
				$assignment->setId(5);
				$inserted = $assignment;
				return $assignment;
			});
		$this->chatService->method('createChatSession')->willReturn(self::session(11));

		$this->service->createAssignment(self::TEAM_AGENT_USER_ID, 'title', 'prompt', 1730000000, '', 'UTC', false, 1234);

		$this->assertNotNull($inserted);
		$this->assertSame(self::REQUESTER_USER_ID, $inserted->getRequesterUserId());
	}

	/**
	 * An origin task of another user must not leak a requester: the requester
	 * is only resolved from tasks of the team agent user creating the assignment.
	 */
	public function testCreateAssignmentWithOriginTaskOfAnotherUserIsNotLinked(): void {
		$this->taskProcessingManager->method('getTask')
			->with(1234)
			->willReturn($this->makeOriginTask('mallory', 'chatty-llm:' . self::SESSION_ID));
		$this->sessionMapper->expects($this->never())->method('getUserSession');

		$inserted = null;
		$this->assignmentMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Assignment $assignment) use (&$inserted): Assignment {
				$assignment->setId(5);
				$inserted = $assignment;
				return $assignment;
			});
		$this->chatService->method('createChatSession')->willReturn(self::session(11));

		$this->service->createAssignment(self::TEAM_AGENT_USER_ID, 'title', 'prompt', 1730000000, '', 'UTC', false, 1234);

		$this->assertNotNull($inserted);
		$this->assertNull($inserted->getRequesterUserId());
	}

	/**
	 * Tasks that are no agency interaction tasks (e.g. a title generation task)
	 * are not accepted as origin tasks.
	 */
	public function testCreateAssignmentWithNonAgencyOriginTaskIsNotLinked(): void {
		$task = new Task(
			'core:text2text:summary',
			['input' => 'text'],
			'assistant:chatty-llm',
			self::TEAM_AGENT_USER_ID,
			'chatty-llm:' . self::SESSION_ID,
		);
		$task->setId(1234);
		$this->taskProcessingManager->method('getTask')
			->with(1234)
			->willReturn($task);
		$this->sessionMapper->expects($this->never())->method('getUserSession');

		$inserted = null;
		$this->assignmentMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Assignment $assignment) use (&$inserted): Assignment {
				$assignment->setId(5);
				$inserted = $assignment;
				return $assignment;
			});
		$this->chatService->method('createChatSession')->willReturn(self::session(11));

		$this->service->createAssignment(self::TEAM_AGENT_USER_ID, 'title', 'prompt', 1730000000, '', 'UTC', false, 1234);

		$this->assertNotNull($inserted);
		$this->assertNull($inserted->getRequesterUserId());
	}

	public function testCreateAssignmentWithUnknownOriginTaskIsNotLinked(): void {
		$this->taskProcessingManager->method('getTask')
			->with(1234)
			->willThrowException(new TaskNotFoundException('task not found'));

		$inserted = null;
		$this->assignmentMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Assignment $assignment) use (&$inserted): Assignment {
				$assignment->setId(5);
				$inserted = $assignment;
				return $assignment;
			});
		$this->chatService->method('createChatSession')->willReturn(self::session(11));

		$this->service->createAssignment(self::TEAM_AGENT_USER_ID, 'title', 'prompt', 1730000000, '', 'UTC', false, 1234);

		$this->assertNotNull($inserted);
		$this->assertNull($inserted->getRequesterUserId());
	}

	/**
	 * The Talk thread carrying the run results is named after the task, with
	 * the "Scheduled task" prefix like the team agent session titles; the generic
	 * name is the fallback when the chat session holding the name is gone.
	 */
	public function testScheduledTaskThreadTitle(): void {
		$assignmentSession = new Session();
		$assignmentSession->setTitle('Weekly report');
		$this->sessionMapper->method('getUserSessionForAssignment')
			->willReturn($assignmentSession);

		$method = new \ReflectionMethod($this->service, 'getScheduledTaskThreadTitle');
		$this->assertSame('Scheduled task - Weekly report', $method->invoke($this->service, $this->makeAssignment(5)));

		$this->sessionMapper->method('getUserSessionForAssignment')
			->willThrowException(new DoesNotExistException('Session not found'));
		$this->assertSame('Scheduled task', $method->invoke($this->service, $this->makeAssignment(5)));
	}

	public function testStoreScheduledTaskThreadStoresTheThreadOnTheAssignment(): void {
		$session = $this->makeSession();
		$session->setThreadId(self::THREAD_ID);
		$assignment = $this->makeAssignment(9);
		$this->assignmentMapper->method('find')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($assignment);

		$updated = null;
		$this->assignmentMapper->expects($this->once())
			->method('update')
			->willReturnCallback(static function (Assignment $assignment) use (&$updated): Assignment {
				$updated = $assignment;
				return $assignment;
			});

		$this->service->storeScheduledTaskThread($session, [9]);

		$this->assertNotNull($updated);
		$this->assertSame(self::THREAD_ID, $updated->getTalkThreadId());
	}

	public function testStoreScheduledTaskThreadSkipsUnchangedThreads(): void {
		$session = $this->makeSession();
		$session->setThreadId(self::THREAD_ID);
		$assignment = $this->makeAssignment(9);
		$assignment->setTalkThreadId(self::THREAD_ID);
		$this->assignmentMapper->method('find')->willReturn($assignment);
		$this->assignmentMapper->expects($this->never())->method('update');

		$this->service->storeScheduledTaskThread($session, [9]);
	}

	public function testStoreScheduledTaskThreadWithoutThreadDoesNothing(): void {
		$session = $this->makeSession();
		$this->assignmentMapper->expects($this->never())->method('find');

		$this->service->storeScheduledTaskThread($session, [9]);
	}

	/**
	 * The team agent access of the requester is re-checked on every run: a requester
	 * who lost it must not get further runs of the task they ordered, delivered
	 * into their Talk thread with their memories.
	 */
	public function testScheduledRunIsSkippedWhenTheRequesterLostTheTeamAgentAccess(): void {
		$session = $this->makeSession();
		$this->sessionMapper->method('getUserSessionForAssignment')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($session);
		$this->assignmentMapper->method('find')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($this->assignmentWithRequester(9));
		$this->teamAgentsService->method('canRequesterAccessTeamAgent')
			->with($session, self::REQUESTER_USER_ID)
			->willReturn(false);

		// the run is skipped without consuming the scheduling slot,
		// so it resumes if the access is granted again
		$this->assignmentMapper->expects(self::never())->method('update');
		$this->sessionMapper->expects(self::never())->method('update');
		$this->teamAgentTalkService->expects(self::never())->method('postAssignmentRunMarker');
		$this->chatService->expects(self::never())->method('createMessage');
		$this->chatService->expects(self::never())->method('scheduleAssignmentMessageGeneration');

		$this->service->scheduleAssignmentRun(self::TEAM_AGENT_USER_ID, 9);
	}

	public function testScheduledRunProceedsWhenTheRequesterHasTheTeamAgentAccess(): void {
		$session = $this->makeSession();
		$this->sessionMapper->method('getUserSessionForAssignment')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($session);
		$this->assignmentMapper->method('find')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($this->assignmentWithRequester(9));
		$this->teamAgentsService->method('canRequesterAccessTeamAgent')
			->with($session, self::REQUESTER_USER_ID)
			->willReturn(true);

		$this->assignmentMapper->expects(self::once())->method('update');
		$this->sessionMapper->expects(self::once())->method('update')
			->with(self::callback(static fn (Session $session): bool => $session->getThreadId() === self::THREAD_ID));
		$this->teamAgentTalkService->expects(self::once())->method('postAssignmentRunMarker')
			->with($session, self::STARTS_AT, self::REQUESTER_USER_ID, 'Scheduled task');
		$this->chatService->expects(self::once())->method('createMessage');
		$this->chatService->expects(self::once())->method('scheduleAssignmentMessageGeneration');

		$this->service->scheduleAssignmentRun(self::TEAM_AGENT_USER_ID, 9);
	}

	/**
	 * The run marker opens the task's Talk thread: the thread id must be
	 * stored on the assignment right away, so that a run that fails before
	 * its reply does not make every further run open a new thread.
	 */
	public function testScheduledRunStoresTheThreadOpenedByTheRunMarker(): void {
		$session = $this->makeSession();
		$this->sessionMapper->method('getUserSessionForAssignment')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($session);
		$assignment = $this->makeAssignment(9);
		$assignment->setRequesterUserId(self::REQUESTER_USER_ID);
		$this->assignmentMapper->method('find')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($assignment);
		$this->teamAgentsService->method('canRequesterAccessTeamAgent')->willReturn(true);
		$this->teamAgentTalkService->method('postAssignmentRunMarker')
			->willReturnCallback(static function (Session $session): void {
				// like postAgentMessage(), the marker remembers the opened thread
				$session->setThreadId(self::THREAD_ID);
			});

		$updated = null;
		$this->assignmentMapper->expects(self::exactly(2))->method('update')
			->willReturnCallback(static function (Assignment $assignment) use (&$updated): Assignment {
				$updated = $assignment;
				return $assignment;
			});

		$this->service->scheduleAssignmentRun(self::TEAM_AGENT_USER_ID, 9);

		$this->assertSame(self::THREAD_ID, $updated?->getTalkThreadId());
	}

	public function testScheduledRunWithoutRunMarkerThreadKeepsTheAssignmentThread(): void {
		$session = $this->makeSession();
		$this->sessionMapper->method('getUserSessionForAssignment')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($session);
		$assignment = $this->makeAssignment(9);
		$assignment->setRequesterUserId(self::REQUESTER_USER_ID);
		$this->assignmentMapper->method('find')
			->with(self::TEAM_AGENT_USER_ID, 9)
			->willReturn($assignment);
		$this->teamAgentsService->method('canRequesterAccessTeamAgent')->willReturn(true);
		// the marker could not be posted: no thread was opened
		$this->teamAgentTalkService->method('postAssignmentRunMarker');

		$this->assignmentMapper->expects(self::exactly(1))->method('update');

		$this->service->scheduleAssignmentRun(self::TEAM_AGENT_USER_ID, 9);
	}
}
