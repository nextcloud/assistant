<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\Assignment;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Migration\Version040300Date20261203120000;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\ChatService;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

/**
 * A scheduled task is an assignment and its chat session: deleting either side deletes both.
 * Runs against a real Nextcloud test server with a real database.
 */
#[Group('DB')]
class ScheduledTaskDeletionTest extends TestCase {

	private const TEST_USER = 'scheduled_task_deletion_test_user';
	private const OTHER_USER = 'scheduled_task_deletion_other_user';

	private AssignmentsService $assignmentsService;
	private ChatService $chatService;
	private AssignmentMapper $assignmentMapper;
	private SessionMapper $sessionMapper;
	private MessageMapper $messageMapper;
	private bool $createdUser = false;

	protected function setUp(): void {
		parent::setUp();

		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::TEST_USER)) {
			$userManager->createUser(self::TEST_USER, self::TEST_USER . '_password123');
			$this->createdUser = true;
		}

		$this->assignmentsService = Server::get(AssignmentsService::class);
		$this->chatService = Server::get(ChatService::class);
		$this->assignmentMapper = Server::get(AssignmentMapper::class);
		$this->sessionMapper = Server::get(SessionMapper::class);
		$this->messageMapper = Server::get(MessageMapper::class);
	}

	protected function tearDown(): void {
		$this->assignmentsService->deleteAllForUser(self::TEST_USER);
		$this->chatService->deleteAllUserChatData(self::TEST_USER);
		if ($this->createdUser) {
			Server::get(IUserManager::class)->get(self::TEST_USER)?->delete();
		}
		parent::tearDown();
	}

	/**
	 * @return array{assignment: Assignment, sessionId: int}
	 */
	private function createTask(string $title): array {
		return $this->assignmentsService->createAssignment(self::TEST_USER, $title, 'Prompt', time(), 'FREQ=DAILY', 'UTC');
	}

	public function testDeleteSessionsDeletesTheirAssignments(): void {
		['assignment' => $deleted, 'sessionId' => $sessionId] = $this->createTask('Deleted');
		['assignment' => $kept] = $this->createTask('Kept');

		$this->chatService->deleteSessions(self::TEST_USER, [$sessionId]);

		$this->assertFalse($this->assignmentMapper->exists(self::TEST_USER, $deleted->getId()));
		$this->assertTrue($this->assignmentMapper->exists(self::TEST_USER, $kept->getId()));
	}

	public function testDeleteSessionDeletesOnlyTheOwnersAssignment(): void {
		['assignment' => $assignment, 'sessionId' => $sessionId] = $this->createTask('Daily digest');

		$this->chatService->deleteSession(self::OTHER_USER, $sessionId);
		$this->assertTrue($this->assignmentMapper->exists(self::TEST_USER, $assignment->getId()));

		$this->chatService->deleteSession(self::TEST_USER, $sessionId);
		$this->assertFalse($this->assignmentMapper->exists(self::TEST_USER, $assignment->getId()));
	}

	public function testDeleteAssignmentDeletesItsSessionAndMessages(): void {
		['assignment' => $deleted, 'sessionId' => $sessionId] = $this->createTask('Deleted');
		['assignment' => $kept, 'sessionId' => $keptSessionId] = $this->createTask('Kept');
		$this->chatService->createMessage(self::TEST_USER, $sessionId, Message::ROLE_ASSISTANT, 'Result of a run');

		$this->assignmentsService->deleteAssignment($deleted);

		$this->assertFalse($this->assignmentMapper->exists(self::TEST_USER, $deleted->getId()));
		$this->assertSame([], $this->sessionMapper->getUserSessionsByIds(self::TEST_USER, [$sessionId]));
		$this->assertSame([], $this->messageMapper->getMessages($sessionId, 0, 10));
		$this->assertTrue($this->assignmentMapper->exists(self::TEST_USER, $kept->getId()));
		$this->assertCount(1, $this->sessionMapper->getUserSessionsByIds(self::TEST_USER, [$keptSessionId]));
	}

	public function testDeleteAssignmentWithoutSession(): void {
		['assignment' => $assignment, 'sessionId' => $sessionId] = $this->createTask('Daily digest');
		$this->messageMapper->deleteMessagesBySession($sessionId);
		$this->sessionMapper->deleteSessionsByUser(self::TEST_USER, [$sessionId]);

		$this->assignmentsService->deleteAssignment($assignment);

		$this->assertFalse($this->assignmentMapper->exists(self::TEST_USER, $assignment->getId()));
	}

	public function testMigrationDeletesOnlySessionsOfDeletedAssignments(): void {
		['sessionId' => $keptSessionId] = $this->createTask('Kept');
		['assignment' => $deleted, 'sessionId' => $orphanedSessionId] = $this->createTask('Deleted');
		$this->chatService->createMessage(self::TEST_USER, $orphanedSessionId, Message::ROLE_ASSISTANT, 'Result of a run');
		$chat = $this->chatService->createChatSession(self::TEST_USER, title: 'Normal chat');
		// what deleting an assignment through the API did before
		$this->assignmentMapper->delete($deleted);

		Server::get(Version040300Date20261203120000::class)
			->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);

		$remaining = array_map(
			static fn (Session $session): int => $session->getId(),
			$this->sessionMapper->getUserSessionsByIds(self::TEST_USER, [$keptSessionId, $orphanedSessionId, $chat->getId()]),
		);
		sort($remaining);
		$this->assertSame([$keptSessionId, $chat->getId()], $remaining);
		$this->assertSame([], $this->messageMapper->getMessages($orphanedSessionId, 0, 10));
	}

	public function testDeleteByIdsLeavesAssignmentsOfOtherUsersAlone(): void {
		['assignment' => $assignment] = $this->createTask('Daily digest');

		$this->assignmentMapper->deleteByIds(self::OTHER_USER, [$assignment->getId()]);

		$this->assertTrue($this->assignmentMapper->exists(self::TEST_USER, $assignment->getId()));
	}
}
