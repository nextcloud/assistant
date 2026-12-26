<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\MessagePersistenceMapper;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Db\TeamAgentMapper;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\SessionSummaryService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ChatServiceRegenerationTest extends TestCase {
	private const USER_ID = 'regeneration_test_user';
	private const SESSION_ID = 42;
	private const MESSAGE_ID = 70;
	private const TASK_ID = 123;

	private ChatService $service;
	private MessageMapper&MockObject $messageMapper;
	private IManager&MockObject $taskProcessingManager;
	private Message $targetMessage;
	private ?Task $scheduledTask = null;
	private ?Message $updatedMessage = null;
	private array $getMessagesCalls = [];
	private int $deleteMessageCalls = 0;
	private int $cancelTaskCalls = 0;
	private bool $updateFails = false;
	private bool $replacementAlreadyExists = false;
	private bool $assignTaskId = true;
	private ?int $deletedMessageId = null;

	protected function setUp(): void {
		parent::setUp();

		$sessionMapper = $this->createMock(SessionMapper::class);
		$sessionMapper->method('exists')->willReturn(true);

		$previousHumanMessage = new Message();
		$previousHumanMessage->setId(self::MESSAGE_ID - 3);
		$previousHumanMessage->setSessionId(self::SESSION_ID);
		$previousHumanMessage->setRole(Message::ROLE_HUMAN);
		$previousHumanMessage->setContent('What is a dog?');
		$previousHumanMessage->setAttachments('[]');

		$previousAssistantMessage = new Message();
		$previousAssistantMessage->setId(self::MESSAGE_ID - 2);
		$previousAssistantMessage->setSessionId(self::SESSION_ID);
		$previousAssistantMessage->setRole(Message::ROLE_ASSISTANT);
		$previousAssistantMessage->setContent('A dog is an animal.');
		$previousAssistantMessage->setAttachments('[]');

		$humanMessage = new Message();
		$humanMessage->setId(self::MESSAGE_ID - 1);
		$humanMessage->setSessionId(self::SESSION_ID);
		$humanMessage->setRole(Message::ROLE_HUMAN);
		$humanMessage->setContent('What is a cat?');
		$humanMessage->setAttachments('[]');

		$this->targetMessage = new Message();
		$this->targetMessage->setId(self::MESSAGE_ID);
		$this->targetMessage->setSessionId(self::SESSION_ID);
		$this->targetMessage->setRole(Message::ROLE_ASSISTANT);
		$this->targetMessage->setContent('A cat is an animal.');
		$this->targetMessage->setAttachments('[]');

		$systemMessage = new Message();
		$systemMessage->setSessionId(self::SESSION_ID);
		$systemMessage->setRole(Message::ROLE_SYSTEM);
		$systemMessage->setContent('Be helpful.');

		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getMessageById')->willReturn($this->targetMessage);
		$this->messageMapper->method('hasHumanMessagesBefore')->willReturn(true);
		$this->messageMapper->method('getFirstNMessages')->willReturn($systemMessage);
		$this->messageMapper->method('getMessages')->willReturnCallback(
			function (int $sessionId, int $cursor, int $limit, string $filterByRole, ?int $excludeMessageId) use ($previousHumanMessage, $previousAssistantMessage, $humanMessage): array {
				$this->getMessagesCalls[] = [$sessionId, $cursor, $limit, $filterByRole, $excludeMessageId];
				return [$previousHumanMessage, $previousAssistantMessage, $humanMessage];
			}
		);
		$this->messageMapper->method('update')->willReturnCallback(function (Message $message): Message {
			if ($this->updateFails) {
				throw new DbException('database error');
			}
			$this->updatedMessage = $message;
			return $message;
		});
		$this->messageMapper->method('getMessageByTaskId')->willReturnCallback(
			function (int $sessionId, int $ocpTaskId): Message {
				if ($this->replacementAlreadyExists && $sessionId === self::SESSION_ID && $ocpTaskId === self::TASK_ID) {
					return new Message();
				}
				throw new DoesNotExistException('Message not found');
			}
		);
		$this->messageMapper->method('deleteMessageById')->willReturnCallback(
			function (int $sessionId, int $messageId): void {
				$this->deleteMessageCalls++;
				$this->deletedMessageId = $messageId;
			}
		);

		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->taskProcessingManager->method('getAvailableTaskTypeIds')->willReturn([]);
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn([
			TextToTextChat::ID => ['optionalInputShape' => []],
		]);
		$this->taskProcessingManager->method('getUserTasksByApp')->willReturn([]);
		$this->taskProcessingManager->method('scheduleTask')->willReturnCallback(function (Task $task): void {
			if ($this->assignTaskId) {
				$task->setId(self::TASK_ID);
			}
			$this->scheduledTask = $task;
		});
		$this->taskProcessingManager->method('cancelTask')->willReturnCallback(function (): void {
			$this->cancelTaskCalls++;
		});

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = ''): string {
				return match ($key) {
					'chat_last_n_messages' => '10',
					default => $default,
				};
			}
		);

		$this->service = new ChatService(
			$this->createMock(IUserManager::class),
			$appConfig,
			$this->createMock(IConfig::class),
			$l10n,
			$sessionMapper,
			$this->messageMapper,
			$this->createMock(MessagePersistenceMapper::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(SessionSummaryService::class),
			$this->taskProcessingManager,
			$this->createMock(LoggerInterface::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IFactory::class),
			$this->createMock(IRootFolder::class),
			$this->createMock(IFilenameValidator::class),
			$this->createMock(IDateTimeFormatter::class),
			$this->createMock(IDateTimeZone::class),
			$this->createMock(TeamAgentMapper::class),
		);
	}

	public function testRegenerationMarksTheOriginalAndExcludesItFromTheHistory(): void {
		$taskId = $this->service->regenerateMessage(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);

		$this->assertSame(self::TASK_ID, $taskId);
		$this->assertSame(self::TASK_ID, $this->updatedMessage?->getReplacementTaskId());
		$this->assertSame(self::MESSAGE_ID, $this->updatedMessage?->getId());
		// the history of the regenerated turn excludes the replaced answer;
		// other getMessages calls (e.g. the pending-generation lookback) are not affected
		$this->assertContains([self::SESSION_ID, 0, 10, '', self::MESSAGE_ID], $this->getMessagesCalls);
		$this->assertSame(0, $this->deleteMessageCalls);
		$this->assertSame(0, $this->cancelTaskCalls);

		$this->assertNotNull($this->scheduledTask);
		$input = $this->scheduledTask->getInput();
		$this->assertSame('What is a cat?', $input['input']);
		$history = $input['history'];
		$this->assertCount(2, $history);
		$this->assertSame('What is a dog?', json_decode($history[0], true)['content']);
		$this->assertSame('A dog is an animal.', json_decode($history[1], true)['content']);
		$this->assertSame('human', json_decode($history[0], true)['role']);
		$this->assertSame('assistant', json_decode($history[1], true)['role']);
	}

	public function testMarkingFailureCancelsTheScheduledTask(): void {
		$this->updateFails = true;

		try {
			$this->service->regenerateMessage(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);
			$this->fail('A regeneration whose marker cannot be written must fail');
		} catch (InternalException) {
		}

		$this->assertSame(1, $this->cancelTaskCalls);
		$this->assertSame(0, $this->deleteMessageCalls);
	}

	public function testAFastReplacementDeletesTheOriginalRightAfterMarking(): void {
		$this->replacementAlreadyExists = true;

		$taskId = $this->service->regenerateMessage(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);

		$this->assertSame(self::TASK_ID, $taskId);
		$this->assertSame(1, $this->deleteMessageCalls);
		$this->assertSame(self::MESSAGE_ID, $this->deletedMessageId);
	}

	public function testRegenerationFailsWhenNoTaskIdIsAssigned(): void {
		$this->assignTaskId = false;

		try {
			$this->service->regenerateMessage(self::USER_ID, self::SESSION_ID, self::MESSAGE_ID);
			$this->fail('A regeneration without a task id must fail');
		} catch (InternalException) {
		}

		$this->assertNull($this->updatedMessage);
		$this->assertSame(0, $this->deleteMessageCalls);
		$this->assertSame(0, $this->cancelTaskCalls);
	}
}
