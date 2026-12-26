<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\ChattyLLMController;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\MessagePersistence;
use OCA\Assistant\Db\ChattyLLM\MessagePersistenceMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AgencyActionService;
use OCA\Assistant\Service\AgentMemoriesService;
use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\RegenerationRefusedException;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ChattyLLMControllerTest extends TestCase {
	private ChatService&MockObject $chatService;
	private ChattyLLMController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->chatService = $this->createMock(ChatService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new ChattyLLMController(
			'assistant',
			$this->createMock(IRequest::class),
			$this->createMock(SessionMapper::class),
			$this->createMock(MessageMapper::class),
			$this->createMock(MessagePersistenceMapper::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
			$this->createMock(ITaskProcessingManager::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IUserManager::class),
			'alice',
			$this->chatService,
			$this->createMock(AgentSkillsService::class),
			$this->createMock(AgentMemoriesService::class),
			$this->createMock(AgencyActionService::class),
		);
	}

	public function testNewSessionFromMessage(): void {
		$session = Session::fromRow(['id' => 42, 'user_id' => 'alice', 'title' => 'Daily news', 'timestamp' => 1767225600]);
		$this->chatService->expects(self::once())->method('createSessionFromMessage')
			->with('alice', 7, 70)
			->willReturn($session);

		$response = $this->controller->newSessionFromMessage(7, 70);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($session->jsonSerialize(), $response->getData()['session']);
	}

	public static function serviceErrorProvider(): array {
		return [
			'not an assistant message' => [new BadRequestException('Only an assistant message can start a conversation'), Http::STATUS_BAD_REQUEST, 'Only an assistant message can start a conversation'],
			'not logged in' => [new UnauthorizedException(), Http::STATUS_UNAUTHORIZED, 'Unauthorized'],
			'not found' => [new NotFoundException('Message not found'), Http::STATUS_NOT_FOUND, 'Message not found'],
			'internal error' => [new InternalException('database is gone'), Http::STATUS_INTERNAL_SERVER_ERROR, 'Failed to create a chat session'],
		];
	}

	#[DataProvider('serviceErrorProvider')]
	public function testNewSessionFromMessageErrors(\Exception $exception, int $status, string $error): void {
		$this->chatService->method('createSessionFromMessage')->willThrowException($exception);

		$response = $this->controller->newSessionFromMessage(7, 70);

		$this->assertSame($status, $response->getStatus());
		$this->assertSame(['error' => $error], $response->getData());
	}

	public function testRegenerateForSession(): void {
		$this->chatService->expects(self::once())->method('regenerateMessage')
			->with('alice', 7, 70)
			->willReturn(123);

		$response = $this->controller->regenerateForSession(7, 70);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['taskId' => 123], $response->getData());
	}

	public function testRegenerateForSessionRefusesAMessageWithoutUserMessage(): void {
		$this->chatService->method('regenerateMessage')
			->willThrowException(new RegenerationRefusedException('This message cannot be regenerated'));

		$response = $this->controller->regenerateForSession(7, 70);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'This message cannot be regenerated', 'userFacingErrorMessage' => 'This message cannot be regenerated'], $response->getData());
	}

	public function testRegenerateForSessionWhenSchedulingFails(): void {
		$this->chatService->method('regenerateMessage')
			->willThrowException(new BadRequestException('session_already_thinking'));

		$response = $this->controller->regenerateForSession(7, 70);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'session_already_thinking'], $response->getData());
	}

	/**
	 * A poll that misses both the message and the record right at the end of
	 * the grace window can still be early: the worker may have claimed the
	 * record between the two reads. Its outcome, not the grace, applies.
	 */
	public function testCheckMessageGenerationHonoursAClaimAcquiredAtTheBoundary(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant:chatty-llm', 'alice', 'chatty-llm:7');
		$task->setId(123);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setEndedAt(time() - 400);
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		$messageMapper = $this->createMock(MessageMapper::class);
		$messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('not stored'));

		$record = new MessagePersistence();
		$record->setSessionId(7);
		$record->setTaskId(123);
		$record->setStatus(MessagePersistence::STATUS_PENDING);
		$record->setCreatedAt(time());
		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		// the first read misses the record, the re-read after the grace sees it
		$messagePersistenceMapper->method('getByTaskId')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new DoesNotExistException('no record')),
				$this->returnValue($record),
			);

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper, $messageMapper);
		$response = $controller->checkMessageGenerationTask(123, 7);

		$this->assertSame(Http::STATUS_EXPECTATION_FAILED, $response->getStatus());
		$this->assertSame(Task::STATUS_SUCCESSFUL, $response->getData()['task_status']);
	}

	private function makeControllerWith(
		SessionMapper&MockObject $sessionMapper,
		ITaskProcessingManager&MockObject $taskProcessingManager,
		MessagePersistenceMapper&MockObject $messagePersistenceMapper,
		?MessageMapper $messageMapper = null,
	): ChattyLLMController {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new ChattyLLMController(
			'assistant',
			$this->createMock(IRequest::class),
			$sessionMapper,
			$messageMapper ?? $this->createMock(MessageMapper::class),
			$messagePersistenceMapper,
			$l10n,
			$this->createMock(LoggerInterface::class),
			$taskProcessingManager,
			$this->createMock(IAppConfig::class),
			$this->createMock(IUserManager::class),
			'alice',
			$this->chatService,
			$this->createMock(AgentSkillsService::class),
			$this->createMock(AgentMemoriesService::class),
			$this->createMock(AgencyActionService::class),
		);
	}

	public function testCancelMessagePersistenceFlagsThePendingRecord(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant', 'alice', null);
		$task->setId(123);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		$messageMapper = $this->createMock(MessageMapper::class);
		$messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('not stored'));

		$record = new MessagePersistence();
		$record->setSessionId(7);
		$record->setStatus(MessagePersistence::STATUS_PENDING);
		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$messagePersistenceMapper->method('getByTaskId')->with(123)->willReturn($record);
		$messagePersistenceMapper->expects(self::once())->method('markCancelled')->with(123)->willReturn(true);

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper, $messageMapper);
		$response = $controller->cancelMessagePersistence(123, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['cancelled' => true], $response->getData());
	}

	public function testCancelMessagePersistenceLeavesUnfinishedTasksAlone(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant', 'alice', null);
		$task->setId(123);
		$task->setStatus(Task::STATUS_RUNNING);
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		// a running task is covered by the regular task cancellation: the
		// persistence record is never looked up
		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$messagePersistenceMapper->expects(self::never())->method('getByTaskId');
		$messagePersistenceMapper->expects(self::never())->method('markCancelled');

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper);
		$response = $controller->cancelMessagePersistence(123, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['cancelled' => false], $response->getData());
	}

	public function testCancelMessagePersistenceOnAnotherSessionIsIgnored(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant', 'alice', null);
		$task->setId(123);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		$messageMapper = $this->createMock(MessageMapper::class);
		$messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('not stored'));

		// the record belongs to a different session: it is not flagged
		$record = new MessagePersistence();
		$record->setSessionId(42);
		$record->setStatus(MessagePersistence::STATUS_PENDING);
		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$messagePersistenceMapper->method('getByTaskId')->with(123)->willReturn($record);
		$messagePersistenceMapper->expects(self::never())->method('markCancelled');

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper, $messageMapper);
		$response = $controller->cancelMessagePersistence(123, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['cancelled' => false], $response->getData());
	}

	/**
	 * A Stop after the task succeeded but before the listener opened its
	 * record: the cancelled tombstone loses the claim race against the
	 * listener and releases the original's regeneration marker
	 */
	public function testCancelMessagePersistenceTombstonesAnUnclaimedTask(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant:chatty-llm', 'alice', 'chatty-llm:7');
		$task->setId(123);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		$messageMapper = $this->createMock(MessageMapper::class);
		$messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('not stored'));
		$messageMapper->expects(self::once())
			->method('clearReplacementTaskId')
			->with(7, 123);

		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$messagePersistenceMapper->method('getByTaskId')
			->willThrowException(new DoesNotExistException('no record'));
		$messagePersistenceMapper->expects(self::once())
			->method('insertCancelledRecord')
			->with(7, 123);
		$messagePersistenceMapper->expects(self::never())->method('markCancelled');

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper, $messageMapper);
		$response = $controller->cancelMessagePersistence(123, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['cancelled' => true], $response->getData());
	}

	/**
	 * A task whose message was already stored has nothing left to stop: no
	 * tombstone, no marker cleanup
	 */
	public function testCancelMessagePersistenceSkipsAnAlreadyStoredMessage(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant:chatty-llm', 'alice', 'chatty-llm:7');
		$task->setId(123);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		$messageMapper = $this->createMock(MessageMapper::class);
		$messageMapper->method('getMessageByTaskId')->willReturn(new Message());
		$messageMapper->expects(self::never())->method('clearReplacementTaskId');

		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$messagePersistenceMapper->expects(self::never())->method('insertCancelledRecord');
		$messagePersistenceMapper->expects(self::never())->method('markCancelled');

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper, $messageMapper);
		$response = $controller->cancelMessagePersistence(123, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['cancelled' => false], $response->getData());
	}

	/**
	 * A poll that finds a cancelled record must not report the stop when the
	 * reply did get stored: a tombstone written around the listener's commit
	 * is stale, and the stored message wins
	 */
	public function testCheckMessageGenerationPrefersAStoredMessageOverAStaleTombstone(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);
		$session = Session::fromRow(['id' => 7, 'user_id' => 'alice', 'title' => 'Chat', 'timestamp' => 1767225600]);
		$sessionMapper->method('getUserSession')->with('alice', 7)->willReturn($session);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant:chatty-llm', 'alice', 'chatty-llm:7');
		$task->setId(123);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setEndedAt(time());
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		$message = new Message();
		$message->setSessionId(7);
		$message->setOcpTaskId(123);
		$message->setRole(Message::ROLE_ASSISTANT);
		$message->setContent('A cat is an animal.');
		$messageMapper = $this->createMock(MessageMapper::class);
		// the first lookup misses the commit, the tombstone re-check finds it
		$messageMapper->method('getMessageByTaskId')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new DoesNotExistException('not stored')),
				$this->returnValue($message),
			);

		$record = new MessagePersistence();
		$record->setSessionId(7);
		$record->setTaskId(123);
		$record->setStatus(MessagePersistence::STATUS_CANCELLED);
		$record->setCreatedAt(time());
		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$messagePersistenceMapper->method('getByTaskId')->willReturn($record);

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper, $messageMapper);
		$response = $controller->checkMessageGenerationTask(123, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('A cat is an animal.', $response->getData()['content']);
	}

	/**
	 * A commit landing between the message lookup and the tombstone insert
	 * makes the record stale: it is dropped instead of cancelling a store
	 * that already happened
	 */
	public function testCancelMessagePersistenceDropsAStaleTombstone(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant:chatty-llm', 'alice', 'chatty-llm:7');
		$task->setId(123);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		$messageMapper = $this->createMock(MessageMapper::class);
		$messageMapper->method('getMessageByTaskId')
			->willReturnOnConsecutiveCalls(
				$this->throwException(new DoesNotExistException('not stored')),
				$this->returnValue(new Message()),
			);
		$messageMapper->expects(self::never())->method('clearReplacementTaskId');

		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$messagePersistenceMapper->method('getByTaskId')
			->willThrowException(new DoesNotExistException('no record'));
		$messagePersistenceMapper->expects(self::once())
			->method('insertCancelledRecord')
			->with(7, 123);
		$messagePersistenceMapper->expects(self::once())
			->method('deleteByTaskIdIfStatus')
			->with(123, MessagePersistence::STATUS_CANCELLED);

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper, $messageMapper);
		$response = $controller->cancelMessagePersistence(123, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['cancelled' => false], $response->getData());
	}

	/**
	 * Without a record the session can only be trusted through the task's
	 * own custom id: a task of another session gets no tombstone
	 */
	public function testCancelMessagePersistenceDoesNotTombstoneAnotherSessionTask(): void {
		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->with('alice', 7)->willReturn(true);

		$task = new Task('core:text2text', ['input' => 'hi'], 'assistant:chatty-llm', 'alice', 'chatty-llm:42');
		$task->setId(123);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$taskProcessingManager->method('getUserTask')->with(123, 'alice')->willReturn($task);

		$messageMapper = $this->createMock(MessageMapper::class);
		$messageMapper->method('getMessageByTaskId')
			->willThrowException(new DoesNotExistException('not stored'));
		$messageMapper->expects(self::never())->method('clearReplacementTaskId');

		$messagePersistenceMapper = $this->createMock(MessagePersistenceMapper::class);
		$messagePersistenceMapper->method('getByTaskId')
			->willThrowException(new DoesNotExistException('no record'));
		$messagePersistenceMapper->expects(self::never())->method('insertCancelledRecord');

		$controller = $this->makeControllerWith($sessionMapper, $taskProcessingManager, $messagePersistenceMapper, $messageMapper);
		$response = $controller->cancelMessagePersistence(123, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['cancelled' => false], $response->getData());
	}
}
