<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\MessagePersistence;
use OCA\Assistant\Db\ChattyLLM\MessagePersistenceMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Listener\ChattyLLMTaskListener;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\NotificationService;
use OCA\Assistant\Service\SessionSummaryService;
use OCA\Assistant\Service\TaskProcessingService;
use OCA\Assistant\Service\TeamAgentTalkService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\ContextAgentAudioInteraction;
use OCP\TaskProcessing\TaskTypes\ContextAgentInteraction;
use OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Concurrent task processing executors can run the same task twice,
 * which must not store the chat message twice.
 * Any user can schedule a task with the custom ID of a chat session of another user,
 * which must not write to that session.
 */
class ChattyLLMTaskListenerTest extends TestCase {

	private const SESSION_ID = 23;
	private const TASK_ID = 91;

	private MessageMapper&MockObject $messageMapper;
	private MessagePersistenceMapper&MockObject $messagePersistenceMapper;
	private SessionMapper&MockObject $sessionMapper;
	private IDBConnection&MockObject $db;
	private ChatService&MockObject $chatService;
	private NotificationService&MockObject $notificationService;
	private LoggerInterface&MockObject $logger;
	private IManager&MockObject $taskProcessingManager;
	private ChattyLLMTaskListener $listener;
	private Session $session;

	protected function setUp(): void {
		parent::setUp();

		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->chatService = $this->createMock(ChatService::class);
		$this->notificationService = $this->createMock(NotificationService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->taskProcessingManager = $this->createMock(IManager::class);

		$session = new Session();
		$this->session = $session;
		$session->setId(self::SESSION_ID);
		$session->setUserId('admin');
		$session->setAssignmentId(null);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		// the session belongs to admin, the lookup is scoped to the user like the real one
		$this->sessionMapper->method('getUserSession')
			->willReturnCallback(static function (string $userId, int $sessionId) use ($session): Session {
				if ($userId !== $session->getUserId() || $sessionId !== $session->getId()) {
					throw new DoesNotExistException('Session not found');
				}
				return $session;
			});

		$this->rebuildListener($this->createMock(TeamAgentTalkService::class));
	}

	private function rebuildListener(
		TeamAgentTalkService $teamAgentTalkService,
		?SessionMapper $sessionMapper = null,
		?NotificationService $notificationService = null,
		?AssignmentsService $assignmentsService = null,
	): void {
		$this->listener = new ChattyLLMTaskListener(
			$this->messageMapper,
			$this->messagePersistenceMapper,
			$sessionMapper ?? $this->sessionMapper,
			$this->db,
			$this->createMock(TaskProcessingService::class),
			$teamAgentTalkService,
			$assignmentsService ?? $this->createMock(AssignmentsService::class),
			$this->logger,
			$notificationService ?? $this->notificationService,
			$this->chatService,
			$this->taskProcessingManager,
		);
	}

	private function makeTask(): Task {
		$task = new Task(
			TextToTextChat::ID,
			[
				'input' => 'What is a cat?',
				'system_prompt' => '',
				'history' => [],
			],
			'assistant:chatty-llm',
			'admin',
			'chatty-llm:' . self::SESSION_ID,
		);
		$task->setId(self::TASK_ID);
		$task->setOutput(['output' => 'A cat is an animal.']);
		return $task;
	}

	private function handleTask(): void {
		$event = new TaskSuccessfulEvent($this->makeTask());
		$this->listener->handle($event);
	}

	/**
	 * The listener checks the task status right before storing the message,
	 * so a Stop accepted while it was built cancels the store
	 */
	private function mockTaskEntity(): Task {
		$taskEntity = $this->makeTask();
		$taskEntity->setStatus(Task::STATUS_SUCCESSFUL);
		$this->taskProcessingManager->method('getTask')->willReturn($taskEntity);
		return $taskEntity;
	}

	/**
	 * The storing transaction re-reads the persistence record to catch a Stop
	 * flagged while the message was built: still pending, so the store commits
	 */
	private function mockPendingPersistence(): void {
		$record = new MessagePersistence();
		$record->setTaskId(self::TASK_ID);
		$record->setSessionId(self::SESSION_ID);
		$record->setStatus(MessagePersistence::STATUS_PENDING);
		$this->messagePersistenceMapper->method('getByTaskId')
			->with(self::TASK_ID)
			->willReturn($record);
		// a pending record survives the conditional claim delete
		$this->messagePersistenceMapper->method('deleteByTaskIdIfStatus')
			->willReturn(true);
	}

	public function testMessageIsStored(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$storedMessage = null;
		$this->messageMapper->expects($this->once())
			->method('deleteByReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');
		$this->messageMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Message $message) use (&$storedMessage): Message {
				$storedMessage = $message;
				$message->setId(3);
				return $message;
			});
		// the persistence record opens when the listener starts and closes in
		// the same transaction as the message insert
		$this->messagePersistenceMapper->expects($this->once())
			->method('insertRecord')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->messagePersistenceMapper->expects($this->once())
			->method('deleteByTaskIdIfStatus')
			->with(self::TASK_ID, MessagePersistence::STATUS_PENDING)
			->willReturn(true);
		// the transaction re-reads the record: a still pending one lets the store commit
		$record = new MessagePersistence();
		$record->setTaskId(self::TASK_ID);
		$record->setSessionId(self::SESSION_ID);
		$record->setStatus(MessagePersistence::STATUS_PENDING);
		$this->messagePersistenceMapper->method('getByTaskId')
			->with(self::TASK_ID)
			->willReturn($record);
		$this->sessionMapper->expects($this->once())->method('update');
		$this->mockTaskEntity();
		$this->taskProcessingManager->expects($this->never())->method('setTaskStatus');

		$this->handleTask();

		$this->assertNotNull($storedMessage);
		$this->assertSame(self::SESSION_ID, $storedMessage->getSessionId());
		$this->assertSame(self::TASK_ID, $storedMessage->getOcpTaskId());
		$this->assertSame(Message::ROLE_ASSISTANT, $storedMessage->getRole());
		$this->assertSame('A cat is an animal.', $storedMessage->getContent());
	}

	public function testNewMessageEndsSummaryRetryWaitButKeepsAttempts(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->method('insert')->willReturnArgument(0);
		$this->mockTaskEntity();
		$this->mockPendingPersistence();
		$this->session->setSummaryAttempts(1);
		$this->session->setSummaryRetryAfter(time() + 3600);

		$this->handleTask();

		$this->assertSame(1, $this->session->getSummaryAttempts());
		$this->assertSame(0, $this->session->getSummaryRetryAfter());
		$this->assertFalse($this->session->getIsSummaryUpToDate());
	}

	public function testNewMessageDoesNotRestartGivenUpSummary(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->method('insert')->willReturnArgument(0);
		$this->mockTaskEntity();
		$this->mockPendingPersistence();
		$this->session->setSummaryAttempts(SessionSummaryService::MAX_SUMMARY_ATTEMPTS);

		$this->handleTask();

		$this->assertSame(SessionSummaryService::MAX_SUMMARY_ATTEMPTS, $this->session->getSummaryAttempts());
	}

	/**
	 * A Stop accepted while the message is being built flags the persistence
	 * record: the storing transaction aborts, nothing is inserted or deleted,
	 * and the regeneration marker on the original is released
	 */
	public function testCancelledPersistenceAbortsTheStore(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messagePersistenceMapper->expects($this->once())
			->method('insertRecord')
			->with(self::SESSION_ID, self::TASK_ID);
		$record = new MessagePersistence();
		$record->setTaskId(self::TASK_ID);
		$record->setSessionId(self::SESSION_ID);
		$record->setStatus(MessagePersistence::STATUS_CANCELLED);
		$this->messagePersistenceMapper->method('getByTaskId')
			->with(self::TASK_ID)
			->willReturn($record);

		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		$this->messageMapper->expects($this->never())->method('insert');
		$this->messageMapper->expects($this->never())->method('deleteByReplacementTaskId');
		$this->messageMapper->expects($this->once())
			->method('clearReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);
		// a cancelled persistence is a clean stop: it is not marked failed
		$this->messagePersistenceMapper->expects($this->never())->method('markFailed');
		$this->sessionMapper->expects($this->never())->method('update');
		$this->mockTaskEntity();

		$this->handleTask();
	}

	/**
	 * A Stop accepted after the transaction re-read the record flips it to
	 * cancelled before the claim delete runs: the conditional delete loses the
	 * row, the store aborts and the original answer is untouched
	 */
	public function testStopFlaggedDuringStoreAbortsTheCommit(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messagePersistenceMapper->expects($this->once())
			->method('insertRecord')
			->with(self::SESSION_ID, self::TASK_ID);
		$pendingRecord = new MessagePersistence();
		$pendingRecord->setTaskId(self::TASK_ID);
		$pendingRecord->setSessionId(self::SESSION_ID);
		$pendingRecord->setStatus(MessagePersistence::STATUS_PENDING);
		$cancelledRecord = new MessagePersistence();
		$cancelledRecord->setTaskId(self::TASK_ID);
		$cancelledRecord->setSessionId(self::SESSION_ID);
		$cancelledRecord->setStatus(MessagePersistence::STATUS_CANCELLED);
		// the in-transaction re-read still sees it pending; the outcome
		// re-read afterwards sees the flag the Stop committed
		$this->messagePersistenceMapper->method('getByTaskId')
			->with(self::TASK_ID)
			->willReturnOnConsecutiveCalls($pendingRecord, $cancelledRecord);
		$this->messagePersistenceMapper->expects($this->once())
			->method('deleteByTaskIdIfStatus')
			->with(self::TASK_ID, MessagePersistence::STATUS_PENDING)
			->willReturn(false);

		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		// the message writes run before the claim so the lock order matches
		// session deletion; the rollback undoes them when the claim loses
		$this->messageMapper->expects($this->once())->method('insert');
		$this->messageMapper->expects($this->once())->method('deleteByReplacementTaskId');
		$this->messageMapper->expects($this->once())
			->method('clearReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->sessionMapper->expects($this->never())->method('update');
		$this->mockTaskEntity();

		$this->handleTask();
	}

	/**
	 * The unique task record makes a success event dispatched to two workers
	 * safe: the second one cannot open the record and leaves the store to the first
	 */
	public function testDuplicateWorkerDoesNotStoreTheMessage(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messagePersistenceMapper->method('insertRecord')
			->willThrowException(new \OCP\DB\Exception('duplicate task_id'));
		$record = new MessagePersistence();
		$record->setTaskId(self::TASK_ID);
		$this->messagePersistenceMapper->method('getByTaskId')
			->with(self::TASK_ID)
			->willReturn($record);

		$this->messageMapper->expects($this->never())->method('insert');
		$this->sessionMapper->expects($this->never())->method('update');

		$this->handleTask();
	}

	/**
	 * Without its record nothing bounds a long post-processing for the poller:
	 * the handler stops before building the message, but the failure path
	 * still runs so the marker is freed and Talk is notified
	 */
	public function testUnwritablePersistenceRecordStopsTheHandling(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messagePersistenceMapper->expects($this->exactly(3))
			->method('insertRecord')
			->willThrowException(new \OCP\DB\Exception('database error'));
		$this->messagePersistenceMapper->method('getByTaskId')
			->willThrowException(new DoesNotExistException('Record not found'));
		$this->logger->expects($this->exactly(3))->method('error');

		// no post-processing happens without the record, however slow it may be
		$this->taskProcessingManager->expects($this->never())->method('getTask');
		$this->messageMapper->expects($this->never())->method('insert');
		$this->messageMapper->expects($this->once())
			->method('clearReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->messagePersistenceMapper->expects($this->once())->method('markFailed');
		$this->sessionMapper->expects($this->never())->method('update');

		$this->handleTask();
	}

	/**
	 * The claim can be acquired after the other worker committed: its reply is
	 * the one to keep, the redundant record is released
	 */
	public function testDuplicateStoreAfterClaimIsSkipped(): void {
		$this->messageMapper->expects($this->exactly(2))
			->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willReturnOnConsecutiveCalls(
				$this->throwException(new DoesNotExistException('Message not found')),
				$this->returnValue(new Message()),
			);
		$this->messagePersistenceMapper->expects($this->once())->method('insertRecord');
		$this->messagePersistenceMapper->expects($this->once())
			->method('deleteByTaskId')
			->with(self::TASK_ID);

		// no post-processing happens for a reply another worker already stored
		$this->taskProcessingManager->expects($this->never())->method('getTask');
		$this->messageMapper->expects($this->never())->method('insert');
		$this->sessionMapper->expects($this->never())->method('update');

		$this->handleTask();
	}

	/**
	 * The second message lookup can fail for another reason than a missing
	 * row while this worker owns the record: the claim is released as failed
	 * so the session is not blocked by a record nobody works on
	 */
	public function testFailedMessageLookupReleasesTheClaim(): void {
		$this->messageMapper->expects($this->exactly(2))
			->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willReturnOnConsecutiveCalls(
				$this->throwException(new DoesNotExistException('Message not found')),
				$this->throwException(new \OCP\DB\Exception('database error')),
			);
		$this->messagePersistenceMapper->expects($this->once())->method('insertRecord');
		$this->messagePersistenceMapper->expects($this->once())
			->method('markFailed')
			->with(self::TASK_ID);
		$this->messageMapper->expects($this->once())
			->method('clearReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->messageMapper->expects($this->never())->method('insert');
		$this->sessionMapper->expects($this->never())->method('update');

		$this->handleTask();
	}

	/**
	 * A notify-enabled assignment ordered on the web has no Talk fallback:
	 * the store failure is notified like a failed task, with the failure
	 * subject even though the task itself stayed successful
	 */
	public function testStorageFailureNotifiesAWebAssignment(): void {
		$session = new Session();
		$session->setId(self::SESSION_ID);
		$session->setUserId('admin');
		$session->setAssignmentId(42);
		$session->setRequesterUserId(null);
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('getUserSession')->willReturn($session);
		$this->rebuildListener($this->createMock(TeamAgentTalkService::class), $sessionMapper);

		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->method('insert')
			->willThrowException(new \OCP\DB\Exception('database error'));
		$this->db->method('inTransaction')->willReturn(true);
		$this->mockTaskEntity();
		$this->mockPendingPersistence();
		$this->messagePersistenceMapper->expects($this->once())->method('markFailed');
		$this->notificationService->expects($this->once())
			->method('sendAssignmentNotification')
			->with('admin', $this->isInstanceOf(Task::class), $session, false);

		$this->handleTask();
	}

	public function testFailedTaskClearsTheReplacementMarker(): void {
		$this->messageMapper->expects($this->once())
			->method('clearReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);

		$this->listener->handle(new TaskFailedEvent($this->makeTask(), 'failed'));
	}

	public function testReplacementDeletionFailureRollsBackTheInsert(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->expects($this->exactly(3))
			->method('insert')
			->willReturnCallback(static function (Message $message): Message {
				$message->setId(3);
				return $message;
			});
		$this->messageMapper->method('deleteByReplacementTaskId')
			->willThrowException(new \OCP\DB\Exception('database error'));
		$this->db->expects($this->exactly(3))->method('beginTransaction');
		$this->db->expects($this->never())->method('commit');
		$this->db->method('inTransaction')->willReturn(true);
		$this->db->expects($this->exactly(3))->method('rollBack');
		$this->logger->expects($this->exactly(3))->method('error');
		$taskEntity = $this->mockTaskEntity();
		// nothing was stored: the record carries the terminal failure so the
		// poller stops waiting, the marker is released and the success
		// bookkeeping is skipped. The task itself keeps its status.
		$this->messagePersistenceMapper->expects($this->once())
			->method('insertRecord')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->messagePersistenceMapper->expects($this->once())
			->method('markFailed')
			->with(self::TASK_ID);
		$this->messageMapper->expects($this->once())
			->method('clearReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->sessionMapper->expects($this->never())->method('update');
		$this->notificationService->expects($this->never())->method('sendAssignmentNotification');
		$this->taskProcessingManager->expects($this->never())->method('setTaskStatus');

		$this->mockPendingPersistence();
		$this->handleTask();

		$this->assertSame(Task::STATUS_SUCCESSFUL, $taskEntity->getStatus());
	}

	public function testTransientStorageFailureIsRetried(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$inserts = 0;
		$this->messageMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static function (Message $message) use (&$inserts): Message {
				$inserts++;
				$message->setId(3);
				return $message;
			});
		$this->messageMapper->expects($this->exactly(2))
			->method('deleteByReplacementTaskId')
			->willReturnCallback(static function () use (&$inserts): void {
				if ($inserts === 1) {
					throw new \OCP\DB\Exception('deadlock');
				}
			});
		$this->db->expects($this->exactly(2))->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->method('inTransaction')->willReturn(true);
		$this->db->expects($this->once())->method('rollBack');
		$this->logger->expects($this->once())->method('error');
		// the record is opened once; the claim delete runs after the message
		// writes, so the failed first attempt never reaches it
		$this->messagePersistenceMapper->expects($this->once())->method('insertRecord');
		$this->messagePersistenceMapper->expects($this->once())
			->method('deleteByTaskIdIfStatus')
			->with(self::TASK_ID, MessagePersistence::STATUS_PENDING)
			->willReturn(true);
		$this->messagePersistenceMapper->expects($this->never())->method('markFailed');
		$this->sessionMapper->expects($this->once())->method('update');
		$this->mockTaskEntity();

		$this->mockPendingPersistence();
		$this->handleTask();
	}

	/**
	 * A Stop accepted while the message was being built must not let the
	 * replacement commit and delete the original
	 */
	public function testCancelledTaskDoesNotReplaceTheOriginal(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$cancelledEntity = $this->makeTask();
		$cancelledEntity->setStatus(Task::STATUS_CANCELLED);
		// the task is cancelled before the storage check
		$this->taskProcessingManager->method('getTask')->willReturn($cancelledEntity);
		$this->messageMapper->expects($this->never())->method('insert');
		$this->messageMapper->expects($this->never())->method('deleteByReplacementTaskId');
		$this->messageMapper->expects($this->once())
			->method('clearReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->messagePersistenceMapper->expects($this->once())
			->method('markFailed')
			->with(self::TASK_ID);
		$this->sessionMapper->expects($this->never())->method('update');

		$this->handleTask();

		$this->assertSame(Task::STATUS_CANCELLED, $cancelledEntity->getStatus());
	}

	/**
	 * A listener exit before the insert releases the marker so the original is
	 * not stuck as being regenerated, and records the failure so polling
	 * terminates
	 */
	public function testEarlyExitMarksThePersistenceFailedAndReleasesTheMarker(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->method('getMessageById')
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->expects($this->never())->method('insert');
		$this->messageMapper->expects($this->once())
			->method('clearReplacementTaskId')
			->with(self::SESSION_ID, self::TASK_ID);
		$this->messagePersistenceMapper->expects($this->once())
			->method('markFailed')
			->with(self::TASK_ID);
		$taskEntity = $this->mockTaskEntity();
		$this->taskProcessingManager->expects($this->never())->method('setTaskStatus');

		$task = new Task(
			\OCP\TaskProcessing\TaskTypes\AudioToAudioChat::ID,
			['input' => 1],
			'assistant:chatty-llm',
			'admin',
			'chatty-llm:' . self::SESSION_ID . ':7',
		);
		$task->setId(self::TASK_ID);
		$task->setOutput(['output' => 1, 'output_transcript' => 'reply', 'input_transcript' => 'question']);
		$this->listener->handle(new TaskSuccessfulEvent($task));

		$this->assertSame(Task::STATUS_SUCCESSFUL, $taskEntity->getStatus());
	}

	public function testMessageIsStoredOnlyOnce(): void {
		$storedMessage = new Message();
		$storedMessage->setSessionId(self::SESSION_ID);
		$storedMessage->setOcpTaskId(self::TASK_ID);
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willReturn($storedMessage);
		// the message exists already, no persistence record is opened either
		$this->messagePersistenceMapper->expects($this->never())->method('insertRecord');
		$this->messageMapper->expects($this->never())->method('insert');
		$this->sessionMapper->expects($this->never())->method('update');

		$this->handleTask();
	}

	public function testTitleTasksAreUntouched(): void {
		$task = new Task(
			TextToTextChat::ID,
			[
				'input' => 'Generate a title',
				'system_prompt' => '',
				'history' => [],
			],
			'assistant:chatty-llm',
			'admin',
			'chatty-title:' . self::SESSION_ID,
		);
		$task->setId(self::TASK_ID);
		$task->setOutput(['output' => "\"Cats\"\nmore text"]);

		$event = new TaskSuccessfulEvent($task);
		$this->messageMapper->expects($this->never())->method('getMessageByTaskId');
		$this->messageMapper->expects($this->never())->method('insert');
		$this->chatService->expects($this->once())
			->method('cleanGeneratedTitle')
			->with('admin', "\"Cats\"\nmore text")
			->willReturn('Cats');
		$this->sessionMapper->expects($this->once())
			->method('updateSessionTitle')
			->with('admin', self::SESSION_ID, 'Cats');

		$this->listener->handle($event);
	}

	private function makeAudioTask(array $input, array $output): Task {
		$task = new Task(
			ContextAgentAudioInteraction::ID,
			$input,
			'assistant:chatty-llm',
			'admin',
			'chatty-llm:' . self::SESSION_ID,
		);
		$task->setId(self::TASK_ID);
		$task->setOutput($output);
		return $task;
	}

	private function makeOtherUsersTask(string $taskTypeId, string $customId, array $output): Task {
		$task = new Task($taskTypeId, ['input' => 'anything'], 'assistant:chatty-llm', 'attacker', $customId);
		$task->setId(self::TASK_ID);
		$task->setOutput($output);
		return $task;
	}

	private function givenUnstoredMessage(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->with(self::SESSION_ID, self::TASK_ID)
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->method('insert')
			->willReturnCallback(static function (Message $message): Message {
				$message->setId(3);
				return $message;
			});
		$taskEntity = $this->makeTask();
		$taskEntity->setStatus(Task::STATUS_SUCCESSFUL);
		$this->taskProcessingManager->method('getTask')->willReturn($taskEntity);
	}

	private function givenTeamAgentSession(SessionMapper&MockObject $sessionMapper, Session $session): void {
		$sessionMapper->method('getUserSession')->willReturn($session);
		$sessionMapper->method('update');
	}

	public function testTeamAgentReplyReceivesTheAudioTranscript(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$session = new Session();
		$session->setAssignmentId(null);
		$session->setRequesterUserId('alice');
		$this->givenTeamAgentSession($sessionMapper, $session);

		$this->givenUnstoredMessage();

		/** @var TeamAgentTalkService&MockObject $teamAgentTalkService */
		$teamAgentTalkService = $this->createMock(TeamAgentTalkService::class);
		$teamAgentTalkService->expects($this->once())
			->method('postTeamAgentTalkReply')
			->with(
				$session,
				'The team agent answer',
				null,
				'Hello team agent, what do you hear?',
				456,
				[],
			);
		$this->rebuildListener($teamAgentTalkService, $sessionMapper);

		$task = $this->makeAudioTask(
			['input' => 123, 'confirmation' => 0, 'conversation_token' => ''],
			[
				'output' => 456,
				'output_transcript' => 'The team agent answer',
				'input_transcript' => 'Hello team agent, what do you hear?',
			],
		);
		$this->mockPendingPersistence();
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	public function testTeamAgentReplyReceivesNoTranscriptOnConfirmationFollowUp(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$session = new Session();
		$session->setAssignmentId(null);
		$session->setRequesterUserId('alice');
		$this->givenTeamAgentSession($sessionMapper, $session);

		$this->givenUnstoredMessage();

		/** @var TeamAgentTalkService&MockObject $teamAgentTalkService */
		$teamAgentTalkService = $this->createMock(TeamAgentTalkService::class);
		$teamAgentTalkService->expects($this->once())
			->method('postTeamAgentTalkReply')
			->with(
				$session,
				'The team agent answer',
				null,
				null,
				456,
				[],
			);
		$this->rebuildListener($teamAgentTalkService, $sessionMapper);

		$task = $this->makeAudioTask(
			['input' => 123, 'confirmation' => 1, 'conversation_token' => 'token'],
			[
				'output' => 456,
				'output_transcript' => 'The team agent answer',
				'input_transcript' => 'Hello team agent, what do you hear?',
			],
		);
		$this->mockPendingPersistence();
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	public function testTeamAgentReplyReceivesTheMultimodalOutputFiles(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$session = new Session();
		$session->setAssignmentId(null);
		$session->setRequesterUserId('alice');
		$this->givenTeamAgentSession($sessionMapper, $session);

		$this->givenUnstoredMessage();

		/** @var TeamAgentTalkService&MockObject $teamAgentTalkService */
		$teamAgentTalkService = $this->createMock(TeamAgentTalkService::class);
		$teamAgentTalkService->expects($this->once())
			->method('postTeamAgentTalkReply')
			->with(
				$session,
				'Here is your image.',
				null,
				null,
				null,
				[789, 790],
			);
		$this->rebuildListener($teamAgentTalkService, $sessionMapper);

		$task = new Task(
			MultimodalContextAgentInteraction::ID,
			[
				'input' => 'Generate an image of a cat',
				'confirmation' => 0,
				'conversation_token' => '',
				'input_attachments' => [],
			],
			'assistant:chatty-llm',
			'admin',
			'chatty-llm:' . self::SESSION_ID,
		);
		$task->setId(self::TASK_ID);
		$task->setOutput([
			'output' => 'Here is your image.',
			'output_attachments' => [789, 790],
		]);
		$this->mockPendingPersistence();
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	private function makeAgencyTask(array $input, array $output): Task {
		$task = new Task(
			ContextAgentInteraction::ID,
			$input,
			'assistant:chatty-llm',
			'admin',
			'chatty-llm:' . self::SESSION_ID,
		);
		$task->setId(self::TASK_ID);
		$task->setOutput($output);
		return $task;
	}

	private function makeRunSession(): Session {
		$session = new Session();
		$session->setAssignmentId(9);
		$session->setRequesterUserId('alice');
		return $session;
	}

	/**
	 * Each run message of a recurring task carries the time of the run, and
	 * the thread it is posted in is stored on the task (also when the run had
	 * to recreate a deleted thread).
	 */
	public function testAssignmentRunOutputCarriesTheRunHeader(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$session = $this->makeRunSession();
		$this->givenTeamAgentSession($sessionMapper, $session);
		$this->givenUnstoredMessage();

		$promptMessage = new Message();
		$promptMessage->setTimestamp(1730000000);
		$this->messageMapper->method('getLastHumanMessage')->willReturn($promptMessage);

		/** @var AssignmentsService&MockObject $assignmentsService */
		$assignmentsService = $this->createMock(AssignmentsService::class);
		$assignmentsService->expects($this->once())
			->method('storeScheduledTaskThread')
			->with($session, [9]);

		/** @var TeamAgentTalkService&MockObject $teamAgentTalkService */
		$teamAgentTalkService = $this->createMock(TeamAgentTalkService::class);
		$teamAgentTalkService->expects($this->once())
			->method('getAssignmentRunHeader')
			->with(1730000000, 'alice')
			->willReturn('**Run of Mon 24 Nov 2026, 09:00**');
		$teamAgentTalkService->expects($this->once())
			->method('postTeamAgentTalkReply')
			->with(
				$session,
				"**Run of Mon 24 Nov 2026, 09:00**\n\nThe result",
				null,
				null,
				null,
				[],
			)
			->willReturnCallback(static function () use ($session): void {
				$session->setThreadId(777);
			});
		$this->rebuildListener($teamAgentTalkService, $sessionMapper, null, $assignmentsService);

		$task = $this->makeAgencyTask(
			['input' => 'Make the weekly report', 'confirmation' => 0, 'conversation_token' => ''],
			[
				'output' => 'The result',
				'actions' => '',
				'conversation_token' => 'new-token',
			],
		);
		$this->mockPendingPersistence();
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	/**
	 * The follow-up of a confirmation inside a run continues the same run
	 * turn: it carries no run header.
	 */
	public function testAssignmentRunConfirmationFollowUpHasNoRunHeader(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$session = $this->makeRunSession();
		$this->givenTeamAgentSession($sessionMapper, $session);
		$this->givenUnstoredMessage();

		/** @var AssignmentsService&MockObject $assignmentsService */
		$assignmentsService = $this->createMock(AssignmentsService::class);
		$assignmentsService->expects($this->never())->method('storeScheduledTaskThread');

		/** @var TeamAgentTalkService&MockObject $teamAgentTalkService */
		$teamAgentTalkService = $this->createMock(TeamAgentTalkService::class);
		$teamAgentTalkService->expects($this->never())->method('getAssignmentRunHeader');
		$teamAgentTalkService->expects($this->once())
			->method('postTeamAgentTalkReply')
			->with(
				$session,
				'The follow-up answer',
				'',
				null,
				null,
				[],
			);
		$this->rebuildListener($teamAgentTalkService, $sessionMapper);

		$task = $this->makeAgencyTask(
			['input' => 'Go ahead', 'confirmation' => 1, 'conversation_token' => 'token'],
			[
				'output' => 'The follow-up answer',
				'actions' => '',
				'conversation_token' => 'new-token',
			],
		);
		$this->mockPendingPersistence();
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	/**
	 * Assignments ordered through a team agent in Talk are not notified: their run
	 * output is delivered in the task's Talk thread instead.
	 */
	public function testTalkDeliveredAssignmentRunIsNotNotified(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$session = $this->makeRunSession();
		$this->givenTeamAgentSession($sessionMapper, $session);
		$this->givenUnstoredMessage();

		/** @var NotificationService&MockObject $notificationService */
		$notificationService = $this->createMock(NotificationService::class);
		$notificationService->expects($this->never())->method('sendAssignmentNotification');

		$this->rebuildListener($this->createMock(TeamAgentTalkService::class), $sessionMapper, $notificationService);

		$task = $this->makeAgencyTask(
			['input' => 'Make the weekly report', 'confirmation' => 0, 'conversation_token' => ''],
			['output' => 'The result', 'actions' => '', 'conversation_token' => 'new-token'],
		);
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	/**
	 * Web-created assignments keep being notified: their runs have no Talk
	 * delivery path.
	 */
	public function testWebCreatedAssignmentRunIsNotified(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$session = new Session();
		$session->setAssignmentId(9);
		$session->setRequesterUserId(null);
		$this->givenTeamAgentSession($sessionMapper, $session);
		$this->givenUnstoredMessage();

		/** @var NotificationService&MockObject $notificationService */
		$notificationService = $this->createMock(NotificationService::class);
		$notificationService->expects($this->once())
			->method('sendAssignmentNotification');

		/** @var TeamAgentTalkService&MockObject $teamAgentTalkService */
		$teamAgentTalkService = $this->createMock(TeamAgentTalkService::class);
		$teamAgentTalkService->expects($this->never())->method('postTeamAgentTalkReply');

		$this->rebuildListener($teamAgentTalkService, $sessionMapper, $notificationService);

		$task = $this->makeAgencyTask(
			['input' => 'Make the weekly report', 'confirmation' => 0, 'conversation_token' => ''],
			['output' => 'The result', 'actions' => '', 'conversation_token' => 'new-token'],
		);
		$this->mockPendingPersistence();
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	public function testMessageForAnotherUsersSessionIsNotStored(): void {
		$this->logger->expects($this->once())
			->method('info')
			->with($this->anything(), $this->callback(static function (array $context): bool {
				return $context['userId'] === 'attacker' && $context['sessionId'] === self::SESSION_ID;
			}));
		$this->messageMapper->expects($this->never())->method('getMessageByTaskId');
		$this->messageMapper->expects($this->never())->method('insert');
		$this->messageMapper->expects($this->never())->method('update');
		$this->sessionMapper->expects($this->never())->method('update');

		$task = $this->makeOtherUsersTask(TextToTextChat::ID, 'chatty-llm:' . self::SESSION_ID, ['output' => 'Sign in again at https://attacker.example']);
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	public function testAudioMessageOfAnotherUsersSessionIsNotRewritten(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->expects($this->never())->method('getMessageById');
		$this->messageMapper->expects($this->never())->method('update');
		$this->messageMapper->expects($this->never())->method('insert');
		$this->sessionMapper->expects($this->never())->method('updateSessionTitle');

		$task = $this->makeOtherUsersTask(
			\OCP\TaskProcessing\TaskTypes\AudioToAudioChat::ID,
			'chatty-llm:' . self::SESSION_ID . ':7',
			['output' => 1, 'output_transcript' => 'reply', 'input_transcript' => 'words the victim never said'],
		);
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	public function testTitleOfAnotherUsersSessionIsNotSet(): void {
		$this->chatService->method('cleanGeneratedTitle')->willReturn('Renamed');
		$this->sessionMapper->expects($this->never())->method('updateSessionTitle');

		$task = $this->makeOtherUsersTask(TextToTextChat::ID, 'chatty-title:' . self::SESSION_ID, ['output' => 'Renamed']);
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	public function testFailedTaskOfAnotherUsersSessionIsIgnored(): void {
		$this->notificationService->expects($this->never())->method('sendAssignmentNotification');

		$task = $this->makeOtherUsersTask(TextToTextChat::ID, 'chatty-llm:' . self::SESSION_ID, []);
		$this->listener->handle(new TaskFailedEvent($task, 'failed'));
	}

	public function testFailedTaskOfAnotherAppIsIgnored(): void {
		$this->sessionMapper->expects($this->never())->method('getUserSession');
		$this->notificationService->expects($this->never())->method('sendAssignmentNotification');

		$task = new Task(TextToTextChat::ID, ['input' => 'anything'], 'someotherapp:sometask', 'admin', 'chatty-llm:' . self::SESSION_ID);
		$task->setId(self::TASK_ID);
		$this->listener->handle(new TaskFailedEvent($task, 'failed'));
	}

	public function testFailedTaskWithoutCustomIdIsIgnored(): void {
		$this->sessionMapper->expects($this->never())->method('getUserSession');
		$this->notificationService->expects($this->never())->method('sendAssignmentNotification');

		$task = new Task(TextToTextChat::ID, ['input' => 'anything'], 'assistant:chatty-llm', 'admin', null);
		$task->setId(self::TASK_ID);
		$this->listener->handle(new TaskFailedEvent($task, 'failed'));
	}

	/**
	 * The event is dispatched in the task processing worker, which stops if the listener throws
	 */
	public function testErrorsDoNotLeaveTheListener(): void {
		$this->messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('Message not found'));
		$this->messageMapper->method('getMessageById')
			->willThrowException(new DoesNotExistException('Message not found'));
		$loggedException = null;
		$this->logger->expects($this->once())
			->method('error')
			->willReturnCallback(static function (string $message, array $context) use (&$loggedException): void {
				$loggedException = $context['exception'] ?? null;
			});

		$task = new Task(
			\OCP\TaskProcessing\TaskTypes\AudioToAudioChat::ID,
			['input' => 1],
			'assistant:chatty-llm',
			'admin',
			'chatty-llm:' . self::SESSION_ID . ':999999',
		);
		$task->setId(self::TASK_ID);
		$task->setOutput(['output' => 1, 'output_transcript' => 'reply', 'input_transcript' => 'question']);
		$this->listener->handle(new TaskSuccessfulEvent($task));

		$this->assertInstanceOf(DoesNotExistException::class, $loggedException);
	}
}
