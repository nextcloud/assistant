<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatExplanationService;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ChatExplanationServiceTest extends TestCase {

	private const USER_ID = 'explain-test-user';
	private const SESSION_ID = 12;
	private const MESSAGE_ID = 34;
	private const CUSTOM_ID = 'chat-explanation:12:34';

	private SessionMapper&MockObject $sessionMapper;
	private MessageMapper&MockObject $messageMapper;
	private IManager&MockObject $taskProcessingManager;
	private ChatExplanationService $service;

	protected function setUp(): void {
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->sessionMapper->method('exists')->willReturnCallback(
			static fn (string $userId, int $sessionId): bool => $userId === self::USER_ID && $sessionId === self::SESSION_ID
		);
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getPreviousNonEmptyHumanMessage')
			->with(self::SESSION_ID, self::MESSAGE_ID)
			->willReturn($this->getMessage(Message::ROLE_HUMAN, 'Summarize the Q4 budget spreadsheet', '[]'));
		$this->taskProcessingManager = $this->createMock(IManager::class);

		$assistantService = $this->createMock(AssistantService::class);
		$assistantService->informationSources = ['get_file_content' => 'Nextcloud Files'];
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->service = new ChatExplanationService(
			$this->sessionMapper,
			$this->messageMapper,
			$this->taskProcessingManager,
			$assistantService,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function getMessage(string $role, string $content, string $sources, ?string $reasoning = null): Message {
		$message = new Message();
		$message->setId(self::MESSAGE_ID);
		$message->setSessionId(self::SESSION_ID);
		$message->setRole($role);
		$message->setContent($content);
		$message->setSources($sources);
		$message->setReasoning($reasoning);
		return $message;
	}

	private function mockAnswer(string $sources = '["get_file_content","mcp_weather","unknown_tool","get_file_content"]', ?string $reasoning = 'I read the file.'): void {
		$this->messageMapper->method('getMessageById')
			->with(self::SESSION_ID, self::MESSAGE_ID)
			->willReturn($this->getMessage(Message::ROLE_ASSISTANT, 'Marketing went over budget.', $sources, $reasoning));
	}

	private function getTask(int $id, int $status, ?string $output = null): Task {
		$task = new Task(TextToText::ID, ['input' => 'prompt'], ChatExplanationService::TASK_APP_ID, self::USER_ID, self::CUSTOM_ID);
		$task->setId($id);
		$task->setStatus($status);
		if ($output !== null) {
			$task->setOutput(['output' => $output]);
		}
		return $task;
	}

	/**
	 * @param list<Task> $existingTasks
	 * @param list<string> $availableTaskTypeIds
	 * @param list<Task> $scheduled filled by reference with the scheduled tasks
	 */
	private function mockTaskProcessing(array $existingTasks, array $availableTaskTypeIds, array &$scheduled): void {
		$this->taskProcessingManager->method('getUserTasksByApp')
			->with(self::USER_ID, ChatExplanationService::TASK_APP_ID, self::CUSTOM_ID)
			->willReturn($existingTasks);
		$this->taskProcessingManager->method('getAvailableTaskTypeIds')->willReturn($availableTaskTypeIds);
		$this->taskProcessingManager->method('scheduleTask')->willReturnCallback(static function (Task $task) use (&$scheduled): void {
			$task->setId(99);
			$scheduled[] = $task;
		});
	}

	public function testSchedulesTextToTextTask(): void {
		$this->mockAnswer();
		$scheduled = [];
		$this->mockTaskProcessing([], [TextToTextChat::ID, TextToText::ID], $scheduled);

		$result = $this->service->requestExplanation(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);

		$this->assertSame(['explanation' => null, 'taskId' => 99], $result);
		$this->assertCount(1, $scheduled);
		$task = $scheduled[0];
		$this->assertSame(TextToText::ID, $task->getTaskTypeId());
		$this->assertSame(ChatExplanationService::TASK_APP_ID, $task->getAppId());
		$this->assertSame(self::USER_ID, $task->getUserId());
		$this->assertSame(self::CUSTOM_ID, $task->getCustomId());
		$input = $task->getInput()['input'];
		$this->assertStringStartsWith(ChatExplanationService::INSTRUCTIONS, $input);
		$this->assertStringContainsString("User's question:\nSummarize the Q4 budget spreadsheet", $input);
		$this->assertStringContainsString("Assistant's answer:\nMarketing went over budget.", $input);
		// tool names are deduplicated and described with the names shown in the chat
		$this->assertStringContainsString("- get_file_content (Nextcloud Files)\n- mcp_weather (MCP server: weather)\n- unknown_tool (unknown_tool)\n\n", $input);
		$this->assertSame(1, substr_count($input, 'get_file_content'));
		$this->assertStringEndsWith("Assistant's reasoning notes:\nI read the file.", $input);
	}

	public function testSchedulesChatTaskWithoutTextToText(): void {
		$this->mockAnswer(reasoning: null);
		$scheduled = [];
		$this->mockTaskProcessing([], [TextToTextChat::ID], $scheduled);

		$this->service->requestExplanation(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);

		$this->assertCount(1, $scheduled);
		$input = $scheduled[0]->getInput();
		$this->assertSame(TextToTextChat::ID, $scheduled[0]->getTaskTypeId());
		$this->assertSame(ChatExplanationService::INSTRUCTIONS, $input['system_prompt']);
		$this->assertSame([], $input['history']);
		$this->assertStringNotContainsString('reasoning notes:', $input['input']);
	}

	public function testRefusesWithoutTextGenerationProvider(): void {
		$this->mockAnswer();
		$scheduled = [];
		$this->mockTaskProcessing([], [], $scheduled);

		$this->expectException(BadRequestException::class);
		$this->service->requestExplanation(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);
	}

	public function testReusesRunningTask(): void {
		$this->mockAnswer();
		$scheduled = [];
		$this->mockTaskProcessing([$this->getTask(5, Task::STATUS_RUNNING)], [TextToText::ID], $scheduled);

		$result = $this->service->requestExplanation(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);

		$this->assertSame(['explanation' => null, 'taskId' => 5], $result);
		$this->assertSame([], $scheduled);
	}

	public function testReturnsOutputOfNewestSuccessfulTask(): void {
		$this->mockAnswer();
		$scheduled = [];
		$this->mockTaskProcessing([
			$this->getTask(3, Task::STATUS_SUCCESSFUL, 'Older explanation'),
			$this->getTask(7, Task::STATUS_FAILED),
			$this->getTask(5, Task::STATUS_SUCCESSFUL, "  Newer explanation\n"),
		], [TextToText::ID], $scheduled);

		$result = $this->service->requestExplanation(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);

		$this->assertSame(['explanation' => 'Newer explanation', 'taskId' => null], $result);
		$this->assertSame([], $scheduled);
	}

	public function testRetriesAfterFailedOrEmptyTask(): void {
		$this->mockAnswer();
		$scheduled = [];
		$this->mockTaskProcessing([
			$this->getTask(3, Task::STATUS_FAILED),
			$this->getTask(4, Task::STATUS_SUCCESSFUL, '  '),
		], [TextToText::ID], $scheduled);

		$result = $this->service->requestExplanation(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);

		$this->assertSame(['explanation' => null, 'taskId' => 99], $result);
		$this->assertCount(1, $scheduled);
	}

	public function testRefusesAnonymousUser(): void {
		$this->expectException(UnauthorizedException::class);
		$this->service->requestExplanation(null, self::SESSION_ID, self::MESSAGE_ID);
	}

	public function testRefusesSessionOfOtherUser(): void {
		$this->messageMapper->expects($this->never())->method('getMessageById');
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(NotFoundException::class);
		$this->service->requestExplanation('other-user', self::SESSION_ID, self::MESSAGE_ID);
	}

	public function testRefusesMessageOfOtherSession(): void {
		$this->messageMapper->method('getMessageById')->willThrowException(new DoesNotExistException(''));
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(NotFoundException::class);
		$this->service->requestExplanation(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);
	}

	/**
	 * @dataProvider unexplainableMessageProvider
	 */
	public function testRefusesMessagesWithoutTools(string $role, ?string $sources): void {
		$this->messageMapper->method('getMessageById')->willReturn($this->getMessage($role, 'Text', $sources ?? ''));
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(BadRequestException::class);
		$this->service->requestExplanation(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);
	}

	public static function unexplainableMessageProvider(): array {
		return [
			'human message' => [Message::ROLE_HUMAN, '["get_file_content"]'],
			'answer without tools' => [Message::ROLE_ASSISTANT, '[]'],
			'answer without sources' => [Message::ROLE_ASSISTANT, null],
			'invalid sources' => [Message::ROLE_ASSISTANT, 'not json'],
		];
	}
}
