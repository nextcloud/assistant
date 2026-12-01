<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\A2aTask;
use OCA\Assistant\Db\A2aTaskMapper;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\A2a\A2aException;
use OCA\Assistant\Service\A2a\A2aTaskService;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\TaskProcessing\Exception\NotFoundException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class A2aTaskServiceTest extends TestCase {

	private const USER = 'alice';
	private const NOW = 1_764_590_400; // 2025-12-01T12:00:00Z

	private A2aTaskMapper&MockObject $a2aTaskMapper;
	private SessionMapper&MockObject $sessionMapper;
	private MessageMapper&MockObject $messageMapper;
	private ChatService&MockObject $chatService;
	private AssistantService&MockObject $assistantService;
	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private A2aTaskService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->a2aTaskMapper = $this->createMock(A2aTaskMapper::class);
		$this->a2aTaskMapper->method('insert')->willReturnArgument(0);
		$this->a2aTaskMapper->method('update')->willReturnArgument(0);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->chatService = $this->createMock(ChatService::class);
		$this->assistantService = $this->createMock(AssistantService::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(fn (string $route, array $params = []) => 'https://nc.example/' . $route . ($params === [] ? '' : '?' . http_build_query($params)));

		// no waiting between the state checks of a blocking call
		$this->service = new class($this->a2aTaskMapper, $this->sessionMapper, $this->messageMapper, $this->chatService, $this->assistantService, $this->taskProcessingManager, $timeFactory, $this->createMock(ITempManager::class), $urlGenerator, $this->createMock(LoggerInterface::class), ) extends A2aTaskService {
			protected function sleep(): void {
			}
		};
	}

	private function a2aTask(string $state, ?int $ocpTaskId = 99, int $sessionId = 7, int $firstMessageId = 12): A2aTask {
		$task = new A2aTask();
		$task->setId(1);
		$task->setTaskId('11111111-2222-4333-8444-555555555555');
		$task->setUserId(self::USER);
		$task->setSessionId($sessionId);
		$task->setOcpTaskId($ocpTaskId);
		$task->setFirstMessageId($firstMessageId);
		$task->setState($state);
		$task->setStateTimestamp(self::NOW - 100);
		$task->setCreatedAt(self::NOW - 200);
		$task->resetUpdatedFields();
		return $task;
	}

	private function ocpTask(int $status, int $id = 99, ?int $endedAt = null): Task {
		$task = new Task('core:contextagent:interaction', ['input' => 'Hello'], 'assistant:chatty-llm', self::USER, 'chatty-llm:7');
		$task->setId($id);
		$task->setStatus($status);
		$task->setEndedAt($endedAt);
		return $task;
	}

	private function message(int $id, string $role, string $content, ?int $ocpTaskId = null, string $sources = '[]', string $attachments = '[]'): Message {
		$message = new Message();
		$message->setId($id);
		$message->setSessionId(7);
		$message->setRole($role);
		$message->setContent($content);
		$message->setTimestamp(self::NOW - 50);
		if ($ocpTaskId !== null) {
			$message->setOcpTaskId($ocpTaskId);
		}
		$message->setSources($sources);
		$message->setAttachments($attachments);
		return $message;
	}

	private function session(?string $pendingActions = null): Session {
		$session = new Session();
		$session->setId(7);
		$session->setUserId(self::USER);
		$session->setAgencyPendingActions($pendingActions);
		return $session;
	}

	/**
	 * A finished chat task whose reply is stored
	 */
	private function expectFinishedChatTask(?string $pendingActions, int $endedAt = self::NOW - 10): void {
		$this->taskProcessingManager->method('getUserTask')->with(99, self::USER)
			->willReturn($this->ocpTask(Task::STATUS_SUCCESSFUL, 99, $endedAt));
		$this->messageMapper->method('getMessageByTaskId')->with(7, 99)
			->willReturn($this->message(13, Message::ROLE_ASSISTANT, 'Hi there', 99));
		$this->sessionMapper->method('getUserSession')->with(self::USER, 7)
			->willReturn($this->session($pendingActions));
	}

	public function testSendMessageStartsATaskInANewContext(): void {
		$this->chatService->expects($this->once())
			->method('createChatSession')
			->with(self::USER, null, null, '', Session::ORIGIN_A2A)
			->willReturn($this->session());
		$this->a2aTaskMapper->method('findInterruptedForSession')->willReturn([]);
		$this->chatService->expects($this->once())
			->method('createMessage')
			->with(self::USER, 7, Message::ROLE_HUMAN, "Hello\n\nWorld", null, null, true)
			->willReturn($this->message(12, Message::ROLE_HUMAN, 'Hello'));
		$this->chatService->expects($this->once())
			->method('scheduleMessageGeneration')
			->with(self::USER, 7, 0)
			->willReturn(99);
		$this->a2aTaskMapper->expects($this->once())->method('insert');

		$task = $this->service->sendMessage(self::USER, [
			'message' => [
				'messageId' => 'm1',
				'role' => 'ROLE_USER',
				'parts' => [['text' => 'Hello'], ['text' => 'World']],
			],
			'configuration' => ['returnImmediately' => true],
		]);

		$this->assertSame(A2aTask::STATE_SUBMITTED, $task->getState());
		$this->assertSame(7, $task->getSessionId());
		$this->assertSame(99, $task->getOcpTaskId());
		$this->assertSame(12, $task->getFirstMessageId());
		$this->assertSame(self::NOW, $task->getCreatedAt());
		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $task->getTaskId());
	}

	public function testSendMessageContinuesAContextAndCancelsItsWaitingTasks(): void {
		$this->sessionMapper->method('exists')->with(self::USER, 7)->willReturn(true);
		$this->chatService->expects($this->never())->method('createChatSession');
		$waiting = $this->a2aTask(A2aTask::STATE_INPUT_REQUIRED);
		$this->a2aTaskMapper->method('findInterruptedForSession')->with(self::USER, 7)->willReturn([$waiting]);
		$this->chatService->method('createMessage')
			->with(self::USER, 7, Message::ROLE_HUMAN, 'Next question', null, null, false)
			->willReturn($this->message(20, Message::ROLE_HUMAN, 'Next question'));
		$this->chatService->method('scheduleMessageGeneration')->with(self::USER, 7, 0)->willReturn(100);

		$task = $this->service->sendMessage(self::USER, [
			'message' => ['parts' => [['text' => 'Next question']], 'contextId' => '7'],
			'configuration' => ['returnImmediately' => true],
		]);

		$this->assertSame(A2aTask::STATE_CANCELED, $waiting->getState());
		$this->assertSame(self::NOW, $waiting->getStateTimestamp());
		$this->assertSame(20, $task->getFirstMessageId());
		$this->assertSame(100, $task->getOcpTaskId());
	}

	public function testSendMessageWaitsForTheReply(): void {
		$this->chatService->method('createChatSession')->willReturn($this->session());
		$this->a2aTaskMapper->method('findInterruptedForSession')->willReturn([]);
		$this->chatService->method('createMessage')->willReturn($this->message(12, Message::ROLE_HUMAN, 'Hello'));
		$this->chatService->method('scheduleMessageGeneration')->willReturn(99);
		$this->taskProcessingManager->method('getUserTask')->with(99, self::USER)
			->willReturnOnConsecutiveCalls(
				$this->ocpTask(Task::STATUS_SCHEDULED),
				$this->ocpTask(Task::STATUS_RUNNING),
				$this->ocpTask(Task::STATUS_SUCCESSFUL, 99, self::NOW - 1),
			);
		$this->messageMapper->method('getMessageByTaskId')->with(7, 99)
			->willReturn($this->message(13, Message::ROLE_ASSISTANT, 'Hi there', 99));
		$this->sessionMapper->method('getUserSession')->willReturn($this->session());

		$task = $this->service->sendMessage(self::USER, [
			'message' => ['parts' => [['text' => 'Hello']]],
		]);

		$this->assertSame(A2aTask::STATE_COMPLETED, $task->getState());
		$this->assertSame(self::NOW - 1, $task->getStateTimestamp());
	}

	public function testSendMessageRefusesUrlFileParts(): void {
		$this->chatService->expects($this->never())->method('createChatSession');
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::CONTENT_TYPE_NOT_SUPPORTED);
		$this->service->sendMessage(self::USER, [
			'message' => ['parts' => [['url' => 'https://example.com/file.pdf', 'mediaType' => 'application/pdf']]],
		]);
	}

	public function testSendMessageRequiresParts(): void {
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::INVALID_PARAMS);
		$this->service->sendMessage(self::USER, ['message' => ['parts' => []]]);
	}

	public function testSendMessageRefusesAnUnknownContext(): void {
		$this->sessionMapper->method('exists')->with(self::USER, 42)->willReturn(false);
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::INVALID_PARAMS);
		$this->service->sendMessage(self::USER, ['message' => ['parts' => [['text' => 'Hi']], 'contextId' => '42']]);
	}

	public function testSendMessageReportsABusyContext(): void {
		$this->sessionMapper->method('exists')->willReturn(true);
		$this->a2aTaskMapper->method('findInterruptedForSession')->willReturn([]);
		$this->chatService->method('createMessage')->willReturn($this->message(20, Message::ROLE_HUMAN, 'Hi'));
		$this->chatService->method('scheduleMessageGeneration')->willThrowException(new BadRequestException('session_already_thinking'));
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::UNSUPPORTED_OPERATION);
		$this->service->sendMessage(self::USER, ['message' => ['parts' => [['text' => 'Hi']], 'contextId' => '7']]);
	}

	public function testSendMessageDeletesTheNewSessionIfTheReplyCannotBeScheduled(): void {
		$this->chatService->method('createChatSession')->willReturn($this->session());
		$this->a2aTaskMapper->method('findInterruptedForSession')->willReturn([]);
		$this->chatService->method('createMessage')->willReturn($this->message(12, Message::ROLE_HUMAN, 'Hi'));
		$this->chatService->method('scheduleMessageGeneration')->willThrowException(new BadRequestException('pre_condition_not_met'));
		$this->chatService->expects($this->once())->method('deleteSession')->with(self::USER, 7);
		$this->expectException(A2aException::class);
		$this->service->sendMessage(self::USER, ['message' => ['parts' => [['text' => 'Hi']]]]);
	}

	public function testResumingAWaitingTaskConfirmsTheActions(): void {
		$task = $this->a2aTask(A2aTask::STATE_INPUT_REQUIRED);
		$this->a2aTaskMapper->method('findByTaskId')->with(self::USER, $task->getTaskId())->willReturn($task);
		$this->expectFinishedChatTask('[{"name":"send_email"}]');
		$this->chatService->expects($this->once())
			->method('createMessage')
			->with(self::USER, 7, Message::ROLE_HUMAN, '', null, null, false)
			->willReturn($this->message(14, Message::ROLE_HUMAN, ''));
		$this->chatService->expects($this->once())
			->method('scheduleMessageGeneration')
			->with(self::USER, 7, 1)
			->willReturn(100);

		$resumed = $this->service->sendMessage(self::USER, [
			'message' => [
				'taskId' => $task->getTaskId(),
				'contextId' => '7',
				'parts' => [['data' => ['confirmation' => true]]],
			],
			'configuration' => ['returnImmediately' => true],
		]);

		$this->assertSame($task->getTaskId(), $resumed->getTaskId());
		$this->assertSame(100, $resumed->getOcpTaskId());
		$this->assertSame(A2aTask::STATE_SUBMITTED, $resumed->getState());
		// the task keeps its first message, the confirmation is part of the same turn
		$this->assertSame(12, $resumed->getFirstMessageId());
	}

	public function testResumingAWaitingTaskWithoutConfirmationRejectsTheActions(): void {
		$task = $this->a2aTask(A2aTask::STATE_INPUT_REQUIRED);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->expectFinishedChatTask('[{"name":"send_email"}]');
		$this->chatService->method('createMessage')->willReturn($this->message(14, Message::ROLE_HUMAN, 'Do not send it'));
		$this->chatService->expects($this->once())->method('scheduleMessageGeneration')->with(self::USER, 7, 0)->willReturn(100);

		$this->service->sendMessage(self::USER, [
			'message' => ['taskId' => $task->getTaskId(), 'parts' => [['text' => 'Do not send it']]],
			'configuration' => ['returnImmediately' => true],
		]);
	}

	public function testResumingAFinishedTaskIsRefused(): void {
		$task = $this->a2aTask(A2aTask::STATE_COMPLETED);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->chatService->expects($this->never())->method('createMessage');
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::UNSUPPORTED_OPERATION);
		$this->service->sendMessage(self::USER, [
			'message' => ['taskId' => $task->getTaskId(), 'parts' => [['data' => ['confirmation' => true]]]],
		]);
	}

	public function testResumingWithAForeignContextIsRefused(): void {
		$task = $this->a2aTask(A2aTask::STATE_INPUT_REQUIRED);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->expectFinishedChatTask('[{"name":"send_email"}]');
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::INVALID_PARAMS);
		$this->service->sendMessage(self::USER, [
			'message' => ['taskId' => $task->getTaskId(), 'contextId' => '8', 'parts' => [['data' => ['confirmation' => true]]]],
		]);
	}

	public function testGetTaskCompletesWhenTheReplyIsStored(): void {
		$task = $this->a2aTask(A2aTask::STATE_WORKING);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->expectFinishedChatTask(null, self::NOW - 10);
		$this->a2aTaskMapper->expects($this->once())->method('update');

		$task = $this->service->getTask(self::USER, $task->getTaskId());

		$this->assertSame(A2aTask::STATE_COMPLETED, $task->getState());
		$this->assertSame(self::NOW - 10, $task->getStateTimestamp());
	}

	public function testGetTaskWaitsForInputWhenActionsArePending(): void {
		$task = $this->a2aTask(A2aTask::STATE_WORKING);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->expectFinishedChatTask('[{"name":"send_email"}]');

		$this->assertSame(A2aTask::STATE_INPUT_REQUIRED, $this->service->getTask(self::USER, $task->getTaskId())->getState());
	}

	public function testGetTaskKeepsWorkingUntilTheReplyIsStored(): void {
		$task = $this->a2aTask(A2aTask::STATE_WORKING);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->taskProcessingManager->method('getUserTask')->willReturn($this->ocpTask(Task::STATUS_SUCCESSFUL));
		$this->messageMapper->method('getMessageByTaskId')->willThrowException(new DoesNotExistException('not yet'));
		$this->a2aTaskMapper->expects($this->never())->method('update');

		$this->assertSame(A2aTask::STATE_WORKING, $this->service->getTask(self::USER, $task->getTaskId())->getState());
	}

	public function testGetTaskMapsAFailedChatTask(): void {
		$task = $this->a2aTask(A2aTask::STATE_SUBMITTED);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->taskProcessingManager->method('getUserTask')->willReturn($this->ocpTask(Task::STATUS_FAILED, 99, self::NOW - 5));

		$task = $this->service->getTask(self::USER, $task->getTaskId());

		$this->assertSame(A2aTask::STATE_FAILED, $task->getState());
		$this->assertSame(self::NOW - 5, $task->getStateTimestamp());
	}

	public function testGetTaskFailsWhenTheChatTaskIsGone(): void {
		$task = $this->a2aTask(A2aTask::STATE_WORKING);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->taskProcessingManager->method('getUserTask')->willThrowException(new NotFoundException('gone'));

		$this->assertSame(A2aTask::STATE_FAILED, $this->service->getTask(self::USER, $task->getTaskId())->getState());
	}

	public function testGetTaskKeepsWaitingWhenTheChatTaskIsGone(): void {
		$task = $this->a2aTask(A2aTask::STATE_INPUT_REQUIRED);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->taskProcessingManager->method('getUserTask')->willThrowException(new NotFoundException('gone'));

		$this->assertSame(A2aTask::STATE_INPUT_REQUIRED, $this->service->getTask(self::USER, $task->getTaskId())->getState());
	}

	public function testGetTaskDoesNotTouchFinishedTasks(): void {
		$task = $this->a2aTask(A2aTask::STATE_CANCELED);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->taskProcessingManager->expects($this->never())->method('getUserTask');

		$this->assertSame(A2aTask::STATE_CANCELED, $this->service->getTask(self::USER, $task->getTaskId())->getState());
	}

	public function testGetUnknownTask(): void {
		$this->a2aTaskMapper->method('findByTaskId')->willThrowException(new DoesNotExistException('nope'));
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::TASK_NOT_FOUND);
		$this->service->getTask(self::USER, 'unknown');
	}

	public function testCancelTaskCancelsTheRunningChatTask(): void {
		$task = $this->a2aTask(A2aTask::STATE_WORKING);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->taskProcessingManager->method('getUserTask')->willReturn($this->ocpTask(Task::STATUS_RUNNING));
		$this->taskProcessingManager->expects($this->once())->method('cancelTask')->with(99);

		$task = $this->service->cancelTask(self::USER, $task->getTaskId());

		$this->assertSame(A2aTask::STATE_CANCELED, $task->getState());
		$this->assertSame(self::NOW, $task->getStateTimestamp());
	}

	public function testCancelTaskLeavesAWaitingTaskAlone(): void {
		$task = $this->a2aTask(A2aTask::STATE_INPUT_REQUIRED);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->expectFinishedChatTask('[{"name":"send_email"}]');
		$this->taskProcessingManager->expects($this->never())->method('cancelTask');

		$this->assertSame(A2aTask::STATE_CANCELED, $this->service->cancelTask(self::USER, $task->getTaskId())->getState());
	}

	public function testCancelingAFinishedTaskIsRefused(): void {
		$task = $this->a2aTask(A2aTask::STATE_COMPLETED);
		$this->a2aTaskMapper->method('findByTaskId')->willReturn($task);
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::TASK_NOT_CANCELABLE);
		$this->service->cancelTask(self::USER, $task->getTaskId());
	}

	public function testListTasksPaginates(): void {
		$tasks = [$this->a2aTask(A2aTask::STATE_COMPLETED), $this->a2aTask(A2aTask::STATE_FAILED)];
		$this->a2aTaskMapper->expects($this->once())
			->method('findForUser')
			->with(self::USER, 7, A2aTask::STATE_COMPLETED, null, 2, 2)
			->willReturn($tasks);
		$this->a2aTaskMapper->method('countForUser')->willReturn(5);

		$page = $this->service->listTasks(self::USER, [
			'contextId' => '7',
			'status' => A2aTask::STATE_COMPLETED,
			'pageSize' => 2,
			'pageToken' => base64_encode('2'),
		]);

		$this->assertSame($tasks, $page['tasks']);
		$this->assertSame(base64_encode('4'), $page['nextPageToken']);
		$this->assertSame(2, $page['pageSize']);
		$this->assertSame(5, $page['totalSize']);
	}

	public function testListTasksLastPageHasNoToken(): void {
		$this->a2aTaskMapper->method('findForUser')->with(self::USER, null, null, self::NOW - 3600, 50, 0)->willReturn([]);
		$this->a2aTaskMapper->method('countForUser')->willReturn(0);

		$page = $this->service->listTasks(self::USER, ['statusTimestampAfter' => gmdate('c', self::NOW - 3600)]);

		$this->assertSame('', $page['nextPageToken']);
	}

	public function testListTasksRefusesAnUnknownState(): void {
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::INVALID_PARAMS);
		$this->service->listTasks(self::USER, ['status' => 'DONE']);
	}

	public function testListTasksRefusesAForeignPageToken(): void {
		$this->expectException(A2aException::class);
		$this->expectExceptionCode(A2aException::INVALID_PARAMS);
		$this->service->listTasks(self::USER, ['pageToken' => 'not-a-token']);
	}

	public function testSerializeTask(): void {
		$task = $this->a2aTask(A2aTask::STATE_COMPLETED);
		$this->messageMapper->method('getMessages')->with(7, 0, 0)->willReturn([
			$this->message(1, Message::ROLE_SYSTEM, 'instructions'),
			$this->message(5, Message::ROLE_HUMAN, 'earlier turn'),
			$this->message(6, Message::ROLE_ASSISTANT, 'earlier reply', 42),
			$this->message(12, Message::ROLE_HUMAN, 'Hello'),
			$this->message(13, Message::ROLE_ASSISTANT, 'Hi there', 99, '[{"url":"https://nc.example/f/1"}]'),
		]);

		$serialized = $this->service->serializeTask($task);

		$this->assertSame($task->getTaskId(), $serialized['id']);
		$this->assertSame('7', $serialized['contextId']);
		$this->assertSame(['state' => A2aTask::STATE_COMPLETED, 'timestamp' => '2025-12-01T11:58:20.000Z'], $serialized['status']);
		$this->assertCount(2, $serialized['history']);
		$this->assertSame('12', $serialized['history'][0]['messageId']);
		$this->assertSame(A2aTaskService::ROLE_USER, $serialized['history'][0]['role']);
		$this->assertSame([['text' => 'Hello', 'mediaType' => 'text/plain']], $serialized['history'][0]['parts']);
		$this->assertSame($task->getTaskId(), $serialized['history'][0]['taskId']);
		$this->assertSame(A2aTaskService::ROLE_AGENT, $serialized['history'][1]['role']);
		$this->assertCount(1, $serialized['artifacts']);
		$this->assertSame('message-13', $serialized['artifacts'][0]['artifactId']);
		$this->assertSame([
			['text' => 'Hi there', 'mediaType' => 'text/markdown'],
			['data' => ['sources' => [['url' => 'https://nc.example/f/1']]]],
		], $serialized['artifacts'][0]['parts']);
		$this->assertSame(7, $serialized['metadata']['nextcloud.assistant/sessionId']);
	}

	public function testSerializeTaskLimitsTheHistoryAndLeavesOutArtifacts(): void {
		$task = $this->a2aTask(A2aTask::STATE_COMPLETED);
		$this->messageMapper->method('getMessages')->willReturn([
			$this->message(12, Message::ROLE_HUMAN, 'Hello'),
			$this->message(13, Message::ROLE_ASSISTANT, 'Hi there', 99),
		]);

		$serialized = $this->service->serializeTask($task, 1, false);

		$this->assertCount(1, $serialized['history']);
		$this->assertSame('13', $serialized['history'][0]['messageId']);
		$this->assertArrayNotHasKey('artifacts', $serialized);
		$this->assertSame([], $this->service->serializeTask($task, 0)['history']);
	}

	public function testSerializeTaskWithFileAttachments(): void {
		$task = $this->a2aTask(A2aTask::STATE_COMPLETED);
		$this->messageMapper->method('getMessages')->willReturn([
			$this->message(12, Message::ROLE_HUMAN, 'Describe this', null, '[]', '[{"type":"File","file_id":500}]'),
			$this->message(13, Message::ROLE_ASSISTANT, '', 99, '[]', '[{"type":"File","file_id":600,"ocp_task_id":99}]'),
		]);
		$this->assistantService->method('getUserFile')->willReturn(null);
		$this->assistantService->method('getTaskOutputFile')->willThrowException(new \Exception('not found'));

		$serialized = $this->service->serializeTask($task);

		$this->assertSame(
			[['text' => 'Describe this', 'mediaType' => 'text/plain'], ['url' => 'https://nc.example/assistant.a2a.getFile?fileId=500']],
			$serialized['history'][0]['parts'],
		);
		$this->assertSame(
			[['url' => 'https://nc.example/assistant.a2a.getFile?fileId=600&ocpTaskId=99']],
			$serialized['artifacts'][0]['parts'],
		);
	}

	public function testSerializeWaitingTaskExplainsTheActions(): void {
		$task = $this->a2aTask(A2aTask::STATE_INPUT_REQUIRED);
		$this->messageMapper->method('getMessages')->willReturn([
			$this->message(12, Message::ROLE_HUMAN, 'Mail Bob'),
			$this->message(13, Message::ROLE_ASSISTANT, 'Shall I send this email?', 99),
		]);
		$this->sessionMapper->method('getUserSession')->willReturn($this->session('[{"name":"send_email","args":{"to":"bob@example.com"}}]'));

		$status = $this->service->serializeTask($task)['status'];

		$this->assertSame(A2aTask::STATE_INPUT_REQUIRED, $status['state']);
		$this->assertSame(A2aTaskService::ROLE_AGENT, $status['message']['role']);
		$this->assertSame('Shall I send this email?', $status['message']['parts'][0]['text']);
		$this->assertSame([['name' => 'send_email', 'args' => ['to' => 'bob@example.com']]], $status['message']['parts'][1]['data']['actions']);
	}

	public function testSerializeFailedTaskCarriesTheError(): void {
		$task = $this->a2aTask(A2aTask::STATE_FAILED);
		$this->messageMapper->method('getMessages')->willReturn([$this->message(12, Message::ROLE_HUMAN, 'Hello')]);
		$ocpTask = $this->ocpTask(Task::STATUS_FAILED);
		$ocpTask->setErrorMessage('Provider exploded');
		$this->taskProcessingManager->method('getUserTask')->willReturn($ocpTask);

		$status = $this->service->serializeTask($task)['status'];

		$this->assertSame([['text' => 'Provider exploded']], $status['message']['parts']);
		$this->assertSame([], $this->service->serializeTask($task)['artifacts']);
	}

	public function testOnChatTaskFinishedUpdatesTheTask(): void {
		$task = $this->a2aTask(A2aTask::STATE_WORKING);
		$this->a2aTaskMapper->method('findByOcpTaskId')->with(99)->willReturn($task);
		$this->expectFinishedChatTask(null);

		$this->service->onChatTaskFinished($this->ocpTask(Task::STATUS_SUCCESSFUL));

		$this->assertSame(A2aTask::STATE_COMPLETED, $task->getState());
	}

	public function testOnChatTaskFinishedIgnoresOtherChatTasks(): void {
		$this->a2aTaskMapper->method('findByOcpTaskId')->willThrowException(new DoesNotExistException('not an A2A task'));
		$this->taskProcessingManager->expects($this->never())->method('getUserTask');

		$this->service->onChatTaskFinished($this->ocpTask(Task::STATUS_SUCCESSFUL, 77));
	}
}
