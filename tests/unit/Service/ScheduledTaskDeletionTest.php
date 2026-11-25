<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\Assignment;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\ChatService;
use OCP\IUserManager;
use OCP\Server;
use Test\TestCase;

/**
 * A scheduled task is an assignment and its chat session: deleting either side deletes both.
 * Runs against a real Nextcloud test server with a real database.
 *
 * @group DB
 */
class ScheduledTaskDeletionTest extends TestCase {

	private const TEST_USER = 'scheduled_task_deletion_test_user';
	private const OTHER_USER = 'scheduled_task_deletion_other_user';

	private AssignmentsService $assignmentsService;
	private ChatService $chatService;
	private AssignmentMapper $assignmentMapper;
	private SessionMapper $sessionMapper;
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

	public function testDeleteByIdsLeavesAssignmentsOfOtherUsersAlone(): void {
		['assignment' => $assignment] = $this->createTask('Daily digest');

		$this->assignmentMapper->deleteByIds(self::OTHER_USER, [$assignment->getId()]);

		$this->assertTrue($this->assignmentMapper->exists(self::TEST_USER, $assignment->getId()));
	}
}
