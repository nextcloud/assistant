<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\Server;
use Test\TestCase;

/**
 * Integration tests for the ChatService chat session deletion methods
 * and for the methods that take the ID of a session of another user.
 *
 * Runs against a real Nextcloud test server with a real database.
 * Creates dedicated test users and cleans up all chat data in tearDown.
 *
 * @group DB
 */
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

	private function createSession(string $userId, ?int $assignmentId = null, ?string $title = null): Session {
		$session = new Session();
		$session->setUserId($userId);
		$session->setAssignmentId($assignmentId);
		$session->setTitle($title);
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

	public function testExportSessionWritesMarkdownWithoutOverwriting(): void {
		$session = $this->createSession(self::TEST_USER, title: 'Title: test');
		$this->createMessage($session->getId(), 'system prompt', Message::ROLE_SYSTEM);
		$this->createMessage($session->getId(), 'first question', Message::ROLE_HUMAN);
		$this->createMessage($session->getId(), 'first answer', Message::ROLE_ASSISTANT);
		$folder = $this->createExportFolder();

		try {
			$firstPath = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getName());
			$this->assertSame('/' . $folder->getName() . '/Title_ test.md', $firstPath);

			$file = $folder->get('Title_ test.md');
			$this->assertInstanceOf(File::class, $file);
			$content = $file->getContent();
			$this->assertStringStartsWith("# Title: test\n\n## User (", $content);
			$this->assertStringContainsString('## Assistant (', $content);
			$this->assertStringNotContainsString('system prompt', $content);
			$questionPosition = strpos($content, 'first question');
			$answerPosition = strpos($content, 'first answer');
			$this->assertNotFalse($questionPosition);
			$this->assertNotFalse($answerPosition);
			$this->assertLessThan($answerPosition, $questionPosition);

			$secondPath = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getName());
			$this->assertSame('/' . $folder->getName() . '/Title_ test (2).md', $secondPath);
			$this->assertSame($content, $file->getContent());
		} finally {
			$folder->delete();
		}
	}

	public function testExportSessionOfAssignmentOnlyContainsAssistantMessages(): void {
		$session = $this->createSession(self::TEST_USER, 999999, 'Assignment');
		$this->createMessage($session->getId(), 'assignment prompt', Message::ROLE_HUMAN);
		$this->createMessage($session->getId(), 'assignment result', Message::ROLE_ASSISTANT);
		$folder = $this->createExportFolder();

		try {
			$this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getName());
			$content = $folder->get('Assignment.md')->getContent();
			$this->assertStringContainsString('assignment result', $content);
			$this->assertStringNotContainsString('assignment prompt', $content);
		} finally {
			$folder->delete();
		}
	}

	public function testExportSessionShortensLongMultibyteTitle(): void {
		$session = $this->createSession(self::TEST_USER, title: str_repeat('ž', 150));
		$folder = $this->createExportFolder();

		try {
			$path = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getName());
			$fileName = basename($path);
			$this->assertSame(str_repeat('ž', ChatService::EXPORT_BASENAME_MAX_BYTES / 2) . '.md', $fileName);
			$this->assertTrue(mb_check_encoding($fileName, 'UTF-8'));

			$secondPath = $this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getName());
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
			$fileName = basename($this->service->exportSession(self::TEST_USER, $session->getId(), $folder->getName()));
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
			'createMessage' => fn () => $this->service->createMessage(self::TEST_USER, $sessionId, Message::ROLE_ASSISTANT, 'planted'),
			'deleteSession' => fn () => $this->service->deleteSession(self::TEST_USER, $sessionId),
			'deleteSessionMessage' => fn () => $this->service->deleteSessionMessage(self::TEST_USER, $sessionId, $messageId),
			'exportSession' => fn () => $this->service->exportSession(self::TEST_USER, $sessionId, ''),
			'getSessionMessage' => fn () => $this->service->getSessionMessage(self::TEST_USER, $sessionId, $messageId),
			'getSessionMessages' => fn () => $this->service->getSessionMessages(self::TEST_USER, $sessionId),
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
				$this->assertNull($result, $name . ' returned data of another user');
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
		$session = $this->createSession(self::TEST_USER, 1);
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
}
