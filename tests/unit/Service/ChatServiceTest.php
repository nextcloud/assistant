<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OC\TaskProcessing\Db\Task as TaskEntity;
use OC\TaskProcessing\Db\TaskMapper;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\MessagePersistence;
use OCA\Assistant\Db\ChattyLLM\MessagePersistenceMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\RegenerationRefusedException;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDateTimeZone;
use OCP\IUserManager;
use OCP\Server;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

/**
 * Integration tests for the ChatService chat session deletion methods
 * and for the methods that take the ID of a session of another user.
 *
 * Runs against a real Nextcloud test server with a real database.
 * Creates dedicated test users and cleans up all chat data in tearDown.
 */
#[Group('DB')]
class ChatServiceTest extends TestCase {

	private const TEST_USER = 'chat_service_test_user';
	private const OTHER_USER = 'chat_service_other_user';

	private ChatService $service;
	private SessionMapper $sessionMapper;
	private MessageMapper $messageMapper;
	/** @var list<string> user IDs created by this test, deleted again in tearDown */
	private array $createdUsers = [];
	/** @var array<string, list<int>> session IDs created by this test, per user ID */
	private array $createdSessionIds = [];
	/** @var list<TaskEntity> tasks created by this test, deleted again in tearDown */
	private array $createdTasks = [];

	protected function setUp(): void {
		parent::setUp();

		/** @var IUserManager $userManager */
		$userManager = Server::get(IUserManager::class);
		foreach ([self::TEST_USER, self::OTHER_USER] as $uid) {
			if (!$userManager->userExists($uid)) {
				$userManager->createUser($uid, $uid . '_password123');
				$this->createdUsers[] = $uid;
			}
		}

		$this->service = Server::get(ChatService::class);
		$this->sessionMapper = Server::get(SessionMapper::class);
		$this->messageMapper = Server::get(MessageMapper::class);
	}

	protected function tearDown(): void {
		// only remove what this test created, the instance is not always in a clean state in CI
		foreach ($this->createdTasks as $task) {
			Server::get(TaskMapper::class)->delete($task);
		}
		foreach ($this->createdSessionIds as $uid => $sessionIds) {
			$this->service->deleteSessions($uid, $sessionIds);
		}
		$userManager = Server::get(IUserManager::class);
		foreach ($this->createdUsers as $uid) {
			if ($userManager->userExists($uid)) {
				$this->service->deleteAllUserChatData($uid);
				$userManager->get($uid)->delete();
			}
		}
		parent::tearDown();
	}

	private function createExportFolder(): Folder {
		$this->loginAsUser(self::TEST_USER);
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_USER);
		return $userFolder->newFolder('chat_service_export_' . bin2hex(random_bytes(5)));
	}

	private function createSession(string $userId, ?string $title = null, ?int $assignmentId = null): Session {
		$session = new Session();
		$session->setUserId($userId);
		$session->setTitle($title);
		$session->setAssignmentId($assignmentId);
		$session->setTimestamp(time());
		$session = $this->sessionMapper->insert($session);
		$this->createdSessionIds[$userId][] = $session->getId();
		return $session;
	}

	private function createMessage(int $sessionId, string $content = 'test message', string $role = Message::ROLE_HUMAN): Message {
		$message = new Message();
		$message->setSessionId($sessionId);
		$message->setRole($role);
		$message->setAttachments('[]');
		$message->setContent($content);
		$message->setSources('[]');
		$message->setTimestamp(time());
		return $this->messageMapper->insert($message);
	}

	private function createTask(string $userId, array $output): int {
		$task = new Task('core:contextagent:interaction', ['input' => 'prompt'], 'assistant:chatty-llm', $userId);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setOutput($output);
		$taskEntity = Server::get(TaskMapper::class)->insert(TaskEntity::fromPublicTask($task));
		$this->createdTasks[] = $taskEntity;
		return $taskEntity->getId();
	}

	private function createAssistantMessage(int $sessionId, ?int $taskId, string $content = 'if (a > b) return "<tag>&";'): Message {
		$message = new Message();
		$message->setSessionId($sessionId);
		$message->setRole(Message::ROLE_ASSISTANT);
		$message->setContent($content);
		$message->setAttachments(json_encode([['type' => 'File', 'file_id' => 123, 'ocp_task_id' => $taskId]]));
		$message->setSources('["news"]');
		$message->setReasoning('thoughts');
		$message->setOcpTaskId($taskId);
		$message->setTimestamp(time());
		return $this->messageMapper->insert($message);
	}

	/**
	 * @return list<Message> All messages of the session, the system message first
	 */
	private function getAllMessages(int $sessionId): array {
		return $this->messageMapper->getMessages($sessionId, 0, 100);
	}

	public function testCreateSessionFromMessage(): void {
		$sourceSession = $this->createSession(self::TEST_USER, 'Daily news');
		$taskId = $this->createTask(self::TEST_USER, ['output' => 'answer', 'conversation_token' => 'signed-token']);
		$sourceMessage = $this->createAssistantMessage($sourceSession->getId(), $taskId);

		$session = $this->service->createSessionFromMessage(self::TEST_USER, $sourceSession->getId(), $sourceMessage->getId());
		$this->createdSessionIds[self::TEST_USER][] = $session->getId();

		$session = $this->sessionMapper->getUserSession(self::TEST_USER, $session->getId());
		$this->assertNotSame($sourceSession->getId(), $session->getId());
		$this->assertSame('Daily news', $session->getTitle());
		$this->assertNull($session->getAssignmentId());
		$this->assertSame('signed-token', $session->getAgencyConversationToken());

		$messages = $this->getAllMessages($session->getId());
		$this->assertCount(2, $messages);
		$this->assertSame(Message::ROLE_SYSTEM, $messages[0]->getRole());
		$this->assertStringNotContainsString($sourceMessage->getContent(), $messages[0]->getContent(), 'the team agent gets the message from its conversation');
		$message = $messages[1];
		$this->assertSame(Message::ROLE_ASSISTANT, $message->getRole());
		$this->assertSame($sourceMessage->getContent(), $message->getContent());
		$this->assertSame($sourceMessage->getAttachments(), $message->getAttachments());
		$this->assertSame($sourceMessage->getSources(), $message->getSources());
		$this->assertSame($sourceMessage->getReasoning(), $message->getReasoning());
		$this->assertSame($taskId, $message->getOcpTaskId());

		$this->assertCount(1, $this->getAllMessages($sourceSession->getId()), 'the source session must not change');
	}

	public function testCreateSessionFromMessageDescribesTheScheduledTaskRun(): void {
		$runSession = $this->createSession(self::TEST_USER, 'Daily news digest');
		$runSession->setAssignmentId(1);
		$this->sessionMapper->update($runSession);
		$this->createMessage($runSession->getId(), 'Summarize the news of last week');
		$longPrompt = str_repeat('a', 2500);
		$this->createMessage($runSession->getId(), $longPrompt);
		$runOutput = $this->createAssistantMessage($runSession->getId(), null);
		$this->createMessage($runSession->getId(), 'Summarize the news of next week');

		$session = $this->service->createSessionFromMessage(self::TEST_USER, $runSession->getId(), $runOutput->getId());
		$this->createdSessionIds[self::TEST_USER][] = $session->getId();

		$instructions = $this->getAllMessages($session->getId())[0]->getContent();
		$runTime = (new \DateTimeImmutable('@' . $runOutput->getTimestamp()))
			->setTimezone(Server::get(IDateTimeZone::class)->getTimeZone($runOutput->getTimestamp(), self::TEST_USER))
			->format('l, Y-m-d H:i T');
		$this->assertStringContainsString('run of the scheduled task "Daily news digest" on ' . $runTime . '.', $instructions);
		$this->assertStringContainsString(str_repeat('a', 2000) . '…', $instructions);
		$this->assertStringNotContainsString(str_repeat('a', 2001), $instructions);
		$this->assertStringNotContainsString('last week', $instructions);
		$this->assertStringNotContainsString('next week', $instructions);
	}

	public function testCreateSessionFromMessageOfAChatDoesNotDescribeARun(): void {
		$sourceSession = $this->createSession(self::TEST_USER, 'Chat');
		$this->createMessage($sourceSession->getId(), 'hi');
		$sourceMessage = $this->createAssistantMessage($sourceSession->getId(), null);

		$session = $this->service->createSessionFromMessage(self::TEST_USER, $sourceSession->getId(), $sourceMessage->getId());
		$this->createdSessionIds[self::TEST_USER][] = $session->getId();

		$this->assertStringNotContainsString('scheduled task', $this->getAllMessages($session->getId())[0]->getContent());
	}

	public function testCreateSessionFromMessageWithoutTeamAgentConversation(): void {
		$sourceSession = $this->createSession(self::TEST_USER);
		$withoutTask = $this->createAssistantMessage($sourceSession->getId(), null);
		$withDeletedTask = $this->createAssistantMessage($sourceSession->getId(), 999999999);
		$withoutToken = $this->createAssistantMessage($sourceSession->getId(), $this->createTask(self::TEST_USER, ['output' => 'answer']));
		$ofOtherUser = $this->createAssistantMessage($sourceSession->getId(), $this->createTask(self::OTHER_USER, ['conversation_token' => 'not-yours']));
		$withPendingActions = $this->createAssistantMessage($sourceSession->getId(), $this->createTask(self::TEST_USER, ['conversation_token' => 'waiting-token', 'actions' => '[{"name":"send_email"}]']));

		foreach ([$withoutTask, $withDeletedTask, $withoutToken, $ofOtherUser, $withPendingActions] as $sourceMessage) {
			$session = $this->service->createSessionFromMessage(self::TEST_USER, $sourceSession->getId(), $sourceMessage->getId());
			$this->createdSessionIds[self::TEST_USER][] = $session->getId();
			$session = $this->sessionMapper->getUserSession(self::TEST_USER, $session->getId());
			$this->assertNull($session->getAgencyConversationToken());
			$messages = $this->getAllMessages($session->getId());
			$this->assertStringContainsString("this message of yours:\n\n" . $sourceMessage->getContent(), $messages[0]->getContent());
			$this->assertSame($sourceMessage->getContent(), $messages[1]->getContent());
		}
	}

	public function testCreateSessionFromMessageWithoutTeamAgentConversationShortensTheQuotedMessage(): void {
		$sourceSession = $this->createSession(self::TEST_USER);
		$sourceMessage = $this->createAssistantMessage($sourceSession->getId(), null, str_repeat('a', 4500));

		$session = $this->service->createSessionFromMessage(self::TEST_USER, $sourceSession->getId(), $sourceMessage->getId());
		$this->createdSessionIds[self::TEST_USER][] = $session->getId();

		$messages = $this->getAllMessages($session->getId());
		$this->assertStringContainsString(str_repeat('a', 4000) . '…', $messages[0]->getContent());
		$this->assertStringNotContainsString(str_repeat('a', 4001), $messages[0]->getContent());
		$this->assertSame($sourceMessage->getContent(), $messages[1]->getContent());
	}

	public function testCreateSessionFromMessageRefusesOtherMessages(): void {
		$sourceSession = $this->createSession(self::TEST_USER);
		$humanMessage = $this->createMessage($sourceSession->getId());
		$messageWithoutText = $this->createAssistantMessage($sourceSession->getId(), null, " \n ");
		$otherSession = $this->createSession(self::TEST_USER);
		$messageOfOtherSession = $this->createAssistantMessage($otherSession->getId(), null);
		$sessionCount = count($this->sessionMapper->getUserSessions(self::TEST_USER, false));

		try {
			$this->service->createSessionFromMessage(self::TEST_USER, $sourceSession->getId(), $humanMessage->getId());
			$this->fail('A human message must not start a conversation');
		} catch (BadRequestException) {
		}
		try {
			$this->service->createSessionFromMessage(self::TEST_USER, $sourceSession->getId(), $messageWithoutText->getId());
			$this->fail('A message without text must not start a conversation');
		} catch (BadRequestException) {
		}
		try {
			$this->service->createSessionFromMessage(self::TEST_USER, $sourceSession->getId(), $messageOfOtherSession->getId());
			$this->fail('A message must be found in the given session only');
		} catch (NotFoundException) {
		}
		$this->assertCount($sessionCount, $this->sessionMapper->getUserSessions(self::TEST_USER, false));
	}

	public function testCreateSessionFromMessageWithoutUser(): void {
		$this->expectException(UnauthorizedException::class);
		$this->service->createSessionFromMessage(null, 1, 1);
	}

	public function testRegenerateMessageRefusesMessagesWithoutUserMessage(): void {
		$sourceSession = $this->createSession(self::TEST_USER);
		$sourceMessage = $this->createAssistantMessage($sourceSession->getId(), null);
		$session = $this->service->createSessionFromMessage(self::TEST_USER, $sourceSession->getId(), $sourceMessage->getId());
		$this->createdSessionIds[self::TEST_USER][] = $session->getId();
		$copiedMessage = $this->getAllMessages($session->getId())[1];
		$humanMessage = $this->createMessage($session->getId());

		foreach ([$copiedMessage, $humanMessage] as $message) {
			try {
				$this->service->regenerateMessage(self::TEST_USER, $session->getId(), $message->getId());
				$this->fail('Message ' . $message->getId() . ' must not be regenerated');
			} catch (RegenerationRefusedException) {
			}
		}
		$this->assertCount(3, $this->getAllMessages($session->getId()));
	}

	public function testRegenerateMessageKeepsTheMessageIfNoGenerationCanBeScheduled(): void {
		$session = $this->createSession(self::TEST_USER);
		$this->createMessage($session->getId());
		$answer = $this->createAssistantMessage($session->getId(), null);
		$runningTask = new Task('core:contextagent:interaction', ['input' => 'prompt'], 'assistant:chatty-llm', self::TEST_USER, 'chatty-llm:' . $session->getId());
		$runningTask->setStatus(Task::STATUS_RUNNING);
		$this->createdTasks[] = Server::get(TaskMapper::class)->insert(TaskEntity::fromPublicTask($runningTask));

		try {
			$this->service->regenerateMessage(self::TEST_USER, $session->getId(), $answer->getId());
			$this->fail('No generation must be scheduled while the session is thinking');
		} catch (BadRequestException $e) {
			$this->assertSame('session_already_thinking', $e->getMessage());
		}
		$messages = $this->getAllMessages($session->getId());
		$this->assertSame($answer->getId(), end($messages)->getId());
		$this->assertNull(end($messages)->getReplacementTaskId());
	}

	/**
	 * A pending record older than its bound is a dead worker's leftover, not
	 * a live persistence: the session schedules generations again
	 */
	public function testStalePersistenceRecordDoesNotBlockRegeneration(): void {
		$session = $this->createSession(self::TEST_USER);
		$this->createMessage($session->getId());
		$answer = $this->createAssistantMessage($session->getId(), null);

		$record = new MessagePersistence();
		$record->setSessionId($session->getId());
		$record->setTaskId(999999);
		$record->setStatus(MessagePersistence::STATUS_PENDING);
		$record->setCreatedAt(time() - MessagePersistence::PENDING_MAX_AGE_SECONDS - 60);
		Server::get(MessagePersistenceMapper::class)->insert($record);

		// no session_already_thinking: the stale record does not even start
		// the drain wait. Scheduling goes on and may fail on the test setup's
		// missing provider — never on the stale record
		try {
			$this->service->regenerateMessage(self::TEST_USER, $session->getId(), $answer->getId());
		} catch (BadRequestException $e) {
			$this->assertNotSame('session_already_thinking', $e->getMessage());
		} catch (\Exception) {
		}
	}

	public function testRegenerateMessageRefusesScheduledTaskRuns(): void {
		$session = $this->createSession(self::TEST_USER, null, 7);
		$this->createMessage($session->getId());
		$answer = $this->createAssistantMessage($session->getId(), null);

		try {
			$this->service->regenerateMessage(self::TEST_USER, $session->getId(), $answer->getId());
			$this->fail('A scheduled task run must not be regenerated');
		} catch (RegenerationRefusedException) {
		}
		$messages = $this->getAllMessages($session->getId());
		$this->assertSame($answer->getId(), end($messages)->getId());
	}

	public function testRegenerateMessageWithoutUser(): void {
		$this->expectException(UnauthorizedException::class);
		$this->service->regenerateMessage(null, 1, 1);
	}

	public function testCreateChatSessionStoresTheRoomToken(): void {
		$session = $this->service->createChatSession(
			self::TEST_USER,
			title: 'My session',
			requesterUserId: self::OTHER_USER,
			roomToken: 'the-room-token',
		);
		$this->createdSessionIds[self::TEST_USER][] = $session->getId();

		$stored = $this->sessionMapper->getUserSession(self::TEST_USER, $session->getId());
		$this->assertSame('the-room-token', $stored->getRoomToken());
		$this->assertSame(self::OTHER_USER, $stored->getRequesterUserId());
	}

	public function testCreateChatSessionWithoutRoomToken(): void {
		$session = $this->service->createChatSession(self::TEST_USER, title: 'My session');
		$this->createdSessionIds[self::TEST_USER][] = $session->getId();

		$stored = $this->sessionMapper->getUserSession(self::TEST_USER, $session->getId());
		$this->assertNull($stored->getRoomToken());
	}

	public function testGetMessagesExcludesAMessageBeforeApplyingTheLimit(): void {
		$session = $this->createSession(self::TEST_USER);
		$first = $this->createMessage($session->getId(), 'first');
		$second = $this->createMessage($session->getId(), 'second');
		$third = $this->createMessage($session->getId(), 'third');
		$excluded = $this->createAssistantMessage($session->getId(), null, 'excluded');

		$messages = $this->messageMapper->getMessages($session->getId(), 0, 2, '', $excluded->getId());

		$this->assertSame([$second->getId(), $third->getId()], array_map(static function (Message $message): int {
			return $message->getId();
		}, $messages));
	}

	public function testReplacementTaskIdMarkerCanBeWrittenClearedAndDeleted(): void {
		$session = $this->createSession(self::TEST_USER);
		$answer = $this->createAssistantMessage($session->getId(), null);
		$replacementTaskId = 123456;

		$answer->setReplacementTaskId($replacementTaskId);
		$this->messageMapper->update($answer);
		$this->assertSame($replacementTaskId, $this->messageMapper->getMessageById($session->getId(), $answer->getId())->getReplacementTaskId());

		$this->messageMapper->clearReplacementTaskId($session->getId(), $replacementTaskId);
		$this->assertNull($this->messageMapper->getMessageById($session->getId(), $answer->getId())->getReplacementTaskId());

		$answer = $this->messageMapper->getMessageById($session->getId(), $answer->getId());
		$answer->setReplacementTaskId($replacementTaskId);
		$this->messageMapper->update($answer);
		$this->messageMapper->deleteByReplacementTaskId($session->getId(), $replacementTaskId);

		$this->expectException(DoesNotExistException::class);
		$this->messageMapper->getMessageById($session->getId(), $answer->getId());
	}

	public function testDeleteSessions(): void {
		$session1 = $this->createSession(self::TEST_USER);
		$session2 = $this->createSession(self::TEST_USER);
		$session3 = $this->createSession(self::TEST_USER);
		$this->createMessage($session1->getId());
		$this->createMessage($session2->getId());
		$this->createMessage($session3->getId());

		$this->service->deleteSessions(self::TEST_USER, [$session1->getId(), $session2->getId(), $session3->getId()]);

		$remainingIds = array_map(static function (Session $session) {
			return $session->getId();
		}, $this->sessionMapper->getUserSessions(self::TEST_USER, false));
		$this->assertNotContains($session1->getId(), $remainingIds);
		$this->assertNotContains($session2->getId(), $remainingIds);
		$this->assertNotContains($session3->getId(), $remainingIds);
		$this->assertCount(0, $this->messageMapper->getMessages($session1->getId(), 0, 100));
		$this->assertCount(0, $this->messageMapper->getMessages($session2->getId(), 0, 100));
		$this->assertCount(0, $this->messageMapper->getMessages($session3->getId(), 0, 100));
	}

	public function testDeleteSessionsLeavesOtherUsersDataAlone(): void {
		$ownSession = $this->createSession(self::TEST_USER);
		$otherSession = $this->createSession(self::OTHER_USER);
		$this->createMessage($ownSession->getId());
		$otherMessage = $this->createMessage($otherSession->getId());

		// the other user's session ID is passed but must not be deleted,
		// unknown IDs are ignored, duplicates are harmless
		$this->service->deleteSessions(self::TEST_USER, [$ownSession->getId(), $otherSession->getId(), $otherSession->getId(), 999999999]);

		$remainingOwnIds = array_map(static function (Session $session) {
			return $session->getId();
		}, $this->sessionMapper->getUserSessions(self::TEST_USER, false));
		$this->assertNotContains($ownSession->getId(), $remainingOwnIds);
		$this->assertCount(0, $this->messageMapper->getMessages($ownSession->getId(), 0, 100));

		$remainingOtherIds = array_map(static function (Session $session) {
			return $session->getId();
		}, $this->sessionMapper->getUserSessions(self::OTHER_USER, false));
		$this->assertContains($otherSession->getId(), $remainingOtherIds);
		$this->assertContains($otherMessage->getContent(), array_map(static function (Message $message) {
			return $message->getContent();
		}, $this->messageMapper->getMessages($otherSession->getId(), 0, 100)));
	}

	public function testDeleteSessionsWithEmptyList(): void {
		$session = $this->createSession(self::TEST_USER);

		$this->service->deleteSessions(self::TEST_USER, []);

		$remainingIds = array_map(static function (Session $session) {
			return $session->getId();
		}, $this->sessionMapper->getUserSessions(self::TEST_USER, false));
		$this->assertContains($session->getId(), $remainingIds);
	}

	public function testDeleteSessionsWithoutUser(): void {
		$this->expectException(UnauthorizedException::class);
		$this->service->deleteSessions(null, [1, 2]);
	}

	public function testDeleteSession(): void {
		$session = $this->createSession(self::TEST_USER);
		$this->createMessage($session->getId());

		$this->service->deleteSession(self::TEST_USER, $session->getId());

		$remainingIds = array_map(static function (Session $session) {
			return $session->getId();
		}, $this->sessionMapper->getUserSessions(self::TEST_USER, false));
		$this->assertNotContains($session->getId(), $remainingIds);
		$this->assertCount(0, $this->messageMapper->getMessages($session->getId(), 0, 100));
	}

	public function testDeleteSessionLeavesOtherUsersDataAlone(): void {
		$otherSession = $this->createSession(self::OTHER_USER);
		$this->createMessage($otherSession->getId());

		$this->service->deleteSession(self::TEST_USER, $otherSession->getId());

		$this->assertSame(self::OTHER_USER, $this->sessionMapper->getUserSession(self::OTHER_USER, $otherSession->getId())->getUserId());
		$this->assertCount(1, $this->messageMapper->getMessages($otherSession->getId(), 0, 100));
	}

	public function testGetSessionExportReturnsFileNameAndMarkdown(): void {
		$session = $this->createSession(self::TEST_USER, title: 'Title/ test');
		$this->createMessage($session->getId(), 'system prompt', Message::ROLE_SYSTEM);
		$this->createMessage($session->getId(), 'a question', Message::ROLE_HUMAN);
		$this->createMessage($session->getId(), 'an answer', Message::ROLE_ASSISTANT);

		$export = $this->service->getSessionExport(self::TEST_USER, $session->getId());

		$this->assertSame('Title_ test.md', $export['fileName']);
		$this->assertStringStartsWith("# Title/ test\n\n## User (", $export['content']);
		$this->assertStringContainsString('an answer', $export['content']);
		$this->assertStringNotContainsString('system prompt', $export['content']);
	}

	public function testGetSessionExportOfOtherUsersSessionIsNotFound(): void {
		$otherSession = $this->createSession(self::OTHER_USER, title: 'Private');
		$this->createMessage($otherSession->getId(), 'secret', Message::ROLE_HUMAN);

		$this->expectException(NotFoundException::class);
		$this->service->getSessionExport(self::TEST_USER, $otherSession->getId());
	}

	public function testExportSessionWritesMarkdownWithoutOverwriting(): void {
		$session = $this->createSession(self::TEST_USER, title: 'Title/ test');
		$this->createMessage($session->getId(), 'system prompt', Message::ROLE_SYSTEM);
		$this->createMessage($session->getId(), 'first question', Message::ROLE_HUMAN);
		$this->createMessage($session->getId(), 'first answer', Message::ROLE_ASSISTANT);
		$folder = $this->createExportFolder();

		try {
			$firstPath = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getId());
			$this->assertSame('/' . $folder->getName() . '/Title_ test.md', $firstPath);

			$file = $folder->get('Title_ test.md');
			$this->assertInstanceOf(File::class, $file);
			$content = $file->getContent();
			$this->assertStringStartsWith("# Title/ test\n\n## User (", $content);
			$this->assertStringContainsString('## Assistant (', $content);
			$this->assertStringNotContainsString('system prompt', $content);
			$questionPosition = strpos($content, 'first question');
			$answerPosition = strpos($content, 'first answer');
			$this->assertNotFalse($questionPosition);
			$this->assertNotFalse($answerPosition);
			$this->assertLessThan($answerPosition, $questionPosition);

			$secondPath = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getId());
			$this->assertSame('/' . $folder->getName() . '/Title_ test (2).md', $secondPath);
			$this->assertSame($content, $file->getContent());
		} finally {
			$folder->delete();
		}
	}

	public function testExportSessionOfAssignmentOnlyContainsAssistantMessages(): void {
		$session = $this->createSession(self::TEST_USER, 'Assignment', 999999);
		$this->createMessage($session->getId(), 'assignment prompt', Message::ROLE_HUMAN);
		$this->createMessage($session->getId(), 'assignment result', Message::ROLE_ASSISTANT);
		$folder = $this->createExportFolder();

		try {
			$this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getId());
			$content = $folder->get('Assignment.md')->getContent();
			$this->assertStringContainsString('assignment result', $content);
			$this->assertStringNotContainsString('assignment prompt', $content);
		} finally {
			$folder->delete();
		}
	}

	public function testExportSessionToUserRootFolder(): void {
		$title = 'export_root_' . bin2hex(random_bytes(5));
		$session = $this->createSession(self::TEST_USER, title: $title);
		$this->loginAsUser(self::TEST_USER);
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::TEST_USER);

		$path = $this->service->exportSession(self::TEST_USER, $session->getId(), $userFolder->getId());
		try {
			$this->assertSame('/' . $title . '.md', $path);
			$this->assertTrue($userFolder->nodeExists($title . '.md'));
		} finally {
			$userFolder->get($path)->delete();
		}
	}

	public function testExportSessionPutsMultilineTitleOnOneLine(): void {
		$session = $this->createSession(self::TEST_USER, title: "First line\nsecond\tline");
		$folder = $this->createExportFolder();

		try {
			$path = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getId());
			$this->assertSame('First line second line.md', basename($path));
			$this->assertSame("# First line second line\n", $folder->get(basename($path))->getContent());
		} finally {
			$folder->delete();
		}
	}

	public function testExportSessionRejectsUnknownFolder(): void {
		$session = $this->createSession(self::TEST_USER, title: 'Title');
		$folder = $this->createExportFolder();
		$folderId = $folder->getId();
		$folder->delete();

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('The selected folder was not found');
		$this->service->exportSession(self::TEST_USER, $session->getId(), $folderId);
	}

	public function testExportSessionRejectsFile(): void {
		$session = $this->createSession(self::TEST_USER, title: 'Title');
		$folder = $this->createExportFolder();

		try {
			$file = $folder->newFile('file.txt', 'content');
			$this->expectException(BadRequestException::class);
			$this->service->exportSession(self::TEST_USER, $session->getId(), $file->getId());
		} finally {
			$folder->delete();
		}
	}

	public function testExportSessionShortensLongMultibyteTitle(): void {
		$session = $this->createSession(self::TEST_USER, title: str_repeat('ž', 150));
		$folder = $this->createExportFolder();

		try {
			$path = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getId());
			$fileName = basename($path);
			$this->assertSame(str_repeat('ž', ChatService::EXPORT_BASENAME_MAX_BYTES / 2) . '.md', $fileName);
			$this->assertTrue(mb_check_encoding($fileName, 'UTF-8'));

			$secondPath = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getId());
			$this->assertSame(str_repeat('ž', ChatService::EXPORT_BASENAME_MAX_BYTES / 2) . ' (2).md', basename($secondPath));
		} finally {
			$folder->delete();
		}
	}

	public function testExportSessionDoesNotSplitMultibyteCharacter(): void {
		// 'a' shifts the 3-byte characters so the byte limit falls inside one of them
		$session = $this->createSession(self::TEST_USER, title: 'a' . str_repeat('€', 100));
		$folder = $this->createExportFolder();

		try {
			$fileName = basename($this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getId()));
			$this->assertTrue(mb_check_encoding($fileName, 'UTF-8'));
			$this->assertLessThanOrEqual(ChatService::EXPORT_BASENAME_MAX_BYTES + strlen('.md'), strlen($fileName));
			$this->assertSame('a' . str_repeat('€', 66) . '.md', $fileName);
		} finally {
			$folder->delete();
		}
	}

	/**
	 * Every public method that takes a session ID must leave a session of another user alone.
	 * The list of calls is compared with the class, so a new method has to be added here.
	 */
	public function testSessionIdMethodsLeaveOtherUsersSessionsAlone(): void {
		$otherSession = $this->createSession(self::OTHER_USER);
		$otherMessage = $this->createMessage($otherSession->getId());
		$sessionId = $otherSession->getId();
		$messageId = $otherMessage->getId();

		$calls = [
			'cancelAssignmentRun' => fn () => $this->service->cancelAssignmentRun(self::TEST_USER, $sessionId),
			'cancelPendingGenerationTasks' => fn () => $this->service->cancelPendingGenerationTasks(self::TEST_USER, $sessionId),
			'createSessionFromMessage' => fn () => $this->service->createSessionFromMessage(self::TEST_USER, $sessionId, $messageId),
			'createMessage' => fn () => $this->service->createMessage(self::TEST_USER, $sessionId, Message::ROLE_ASSISTANT, 'planted'),
			'deleteSession' => fn () => $this->service->deleteSession(self::TEST_USER, $sessionId),
			'deleteSessionMessage' => fn () => $this->service->deleteSessionMessage(self::TEST_USER, $sessionId, $messageId),
			'exportSession' => fn () => $this->service->exportSession(self::TEST_USER, $sessionId, 0),
			'getSessionExport' => fn () => $this->service->getSessionExport(self::TEST_USER, $sessionId),
			'getSessionMessage' => fn () => $this->service->getSessionMessage(self::TEST_USER, $sessionId, $messageId),
			'getSessionMessages' => fn () => $this->service->getSessionMessages(self::TEST_USER, $sessionId),
			'regenerateMessage' => fn () => $this->service->regenerateMessage(self::TEST_USER, $sessionId, $messageId),
			'scheduleAssignmentMessageGeneration' => fn () => $this->service->scheduleAssignmentMessageGeneration(self::TEST_USER, $sessionId),
			'scheduleMessageGeneration' => fn () => $this->service->scheduleMessageGeneration(self::TEST_USER, $sessionId),
			'scheduleTitleGeneration' => fn () => $this->service->scheduleTitleGeneration(self::TEST_USER, $sessionId),
			'updateSession' => fn () => $this->service->updateSession(self::TEST_USER, $sessionId, 'renamed', true),
		];

		$methodsWithSessionId = [];
		foreach ((new \ReflectionClass(ChatService::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
			foreach ($method->getParameters() as $parameter) {
				if ($parameter->getName() === 'sessionId') {
					$methodsWithSessionId[] = $method->getName();
				}
			}
		}
		$checkedMethods = array_keys($calls);
		sort($methodsWithSessionId);
		sort($checkedMethods);
		$this->assertSame($methodsWithSessionId, $checkedMethods, 'A ChatService method takes a session ID but is not checked here');

		foreach ($calls as $name => $call) {
			try {
				$result = $call();
				// cancelPendingGenerationTasks returns the number of cancelled tasks,
				// a non-zero count would mean it cancelled another user's tasks
				$this->assertTrue($result === null || (is_int($result) && $result === 0), $name . ' returned data of another user');
			} catch (NotFoundException) {
				// refused
			}
			$session = $this->sessionMapper->getUserSession(self::OTHER_USER, $sessionId);
			$this->assertNull($session->getTitle(), $name . ' changed the title');
			$this->assertFalse((bool)$session->getIsRemembered(), $name . ' changed the session');
			$messages = $this->messageMapper->getMessages($sessionId, 0, 100);
			$this->assertCount(1, $messages, $name . ' changed the messages');
			$this->assertSame($otherMessage->getContent(), $messages[0]->getContent(), $name . ' changed a message');
		}
	}

	/**
	 * @return array<int, int> Session ID => number of matching messages, sorted by session ID
	 */
	private function searchCounts(string $userId, string $query, bool $isAssignment = false): array {
		$counts = array_map(static fn (array $match): int => $match['count'], $this->service->searchMessages($userId, $query, $isAssignment));
		ksort($counts);
		return $counts;
	}

	public function testSearchMessagesReturnsTheNewestMatch(): void {
		$session = $this->createSession(self::TEST_USER);
		$this->createMessage($session->getId(), 'first banana');
		$newestMatch = $this->createMessage($session->getId(), 'second banana');
		$this->createMessage($session->getId(), 'no match after it');

		$this->assertSame(
			[$session->getId() => ['count' => 2, 'last_match_id' => $newestMatch->getId()]],
			$this->service->searchMessages(self::TEST_USER, 'banana', false),
		);
	}

	public function testSearchMessages(): void {
		$session = $this->createSession(self::TEST_USER);
		$this->createMessage($session->getId(), 'Where did I put my Banana?');
		$this->createMessage($session->getId(), 'apples only');
		$otherSession = $this->createSession(self::TEST_USER);
		$this->createMessage($otherSession->getId(), 'You put the banana in the fridge', Message::ROLE_ASSISTANT);
		$this->createMessage($otherSession->getId(), 'BANANA split?');
		$otherUserSession = $this->createSession(self::OTHER_USER);
		$this->createMessage($otherUserSession->getId(), 'banana');

		// case-insensitive, both roles, only the user's own sessions
		$this->assertSame([$session->getId() => 1, $otherSession->getId() => 2], $this->searchCounts(self::TEST_USER, 'banana'));
	}

	public function testSearchMessagesCountsAreNotCapped(): void {
		$session = $this->createSession(self::TEST_USER);
		for ($i = 0; $i < 250; $i++) {
			$this->createMessage($session->getId(), 'banana ' . $i);
		}
		$olderSession = $this->createSession(self::TEST_USER);
		$this->createMessage($olderSession->getId(), 'one more banana');

		$this->assertSame([$session->getId() => 250, $olderSession->getId() => 1], $this->searchCounts(self::TEST_USER, 'banana'));
	}

	public function testSearchMessagesEscapesWildcards(): void {
		$session = $this->createSession(self::TEST_USER);
		$this->createMessage($session->getId(), 'progress is 100% done');
		$this->createMessage($session->getId(), 'progress is 1000 done');

		$this->assertSame([$session->getId() => 1], $this->searchCounts(self::TEST_USER, '100%'));
		$this->assertSame([], $this->searchCounts(self::TEST_USER, '1_0%'));
	}

	public function testSearchMessagesIgnoresSystemMessages(): void {
		$session = $this->createSession(self::TEST_USER);
		$this->createMessage($session->getId(), 'Always answer about bananas', Message::ROLE_SYSTEM);

		$this->assertSame([], $this->searchCounts(self::TEST_USER, 'banana'));
	}

	public function testSearchMessagesInAssignmentsOnlyMatchesAssistantMessages(): void {
		$session = $this->createSession(self::TEST_USER, assignmentId: 1);
		$this->createMessage($session->getId(), 'Summarize the banana news');
		$this->createMessage($session->getId(), 'Banana prices went up', Message::ROLE_ASSISTANT);

		$this->assertSame([$session->getId() => 1], $this->searchCounts(self::TEST_USER, 'banana', true));
		$this->assertSame([], $this->searchCounts(self::TEST_USER, 'banana'));
	}

	public function testSearchMessagesWithEmptyQuery(): void {
		$this->expectException(BadRequestException::class);
		$this->service->searchMessages(self::TEST_USER, '  ', false);
	}

	public function testSearchMessagesWithTooShortQuery(): void {
		$this->expectException(BadRequestException::class);
		// two characters, three bytes
		$this->service->searchMessages(self::TEST_USER, ' fé ', false);
	}

	public function testSearchMessagesWithMinimumLengthQuery(): void {
		$session = $this->createSession(self::TEST_USER);
		$this->createMessage($session->getId(), 'Où est le café ?');

		$this->assertSame([$session->getId() => 1], $this->searchCounts(self::TEST_USER, ' afé '));
	}

	/**
	 * The team agent sessions of a deleted human requester are owned by the team agent
	 * user: they are deleted through the requester_user_id column, while the
	 * requester's own sessions are left alone by this method.
	 */
	public function testDeleteAllTeamAgentChatDataOfRequester(): void {
		$teamAgentSession = $this->createSession(self::OTHER_USER);
		$teamAgentSession->setRequesterUserId(self::TEST_USER);
		$this->sessionMapper->update($teamAgentSession);
		$requesterSession = $this->createSession(self::TEST_USER);
		$this->createMessage($teamAgentSession->getId());
		$this->createMessage($requesterSession->getId());

		$this->service->deleteAllTeamAgentChatDataOfRequester(self::TEST_USER);

		$this->assertCount(0, $this->messageMapper->getMessages($teamAgentSession->getId(), 0, 100));
		$this->assertCount(0, $this->sessionMapper->getUserSessions(self::OTHER_USER, false));
		$remainingRequesterIds = array_map(static fn (Session $session) => $session->getId(), $this->sessionMapper->getUserSessions(self::TEST_USER, false));
		$this->assertSame([$requesterSession->getId()], $remainingRequesterIds);
	}
}
