<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\AssignmentsApiController;
use OCA\Assistant\Db\Assignment;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class AssignmentsApiControllerTest extends TestCase {
	// 2026-01-01T00:00:00Z
	private const STARTS_AT = 1767225600;

	private AssignmentMapper&MockObject $assignmentMapper;
	private SessionMapper&MockObject $sessionMapper;
	private AssignmentsService&MockObject $assignmentsService;
	private AssignmentsApiController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->assignmentMapper = $this->createMock(AssignmentMapper::class);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->assignmentsService = $this->createMock(AssignmentsService::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn((new \DateTimeImmutable())->setTimestamp(self::STARTS_AT));

		$this->controller = new AssignmentsApiController(
			'assistant',
			$this->createMock(IRequest::class),
			'alice',
			$this->assignmentMapper,
			$this->createMock(LoggerInterface::class),
			$timeFactory,
			$this->assignmentsService,
			$this->sessionMapper,
		);
	}

	private static function assignment(int $id): Assignment {
		return Assignment::fromRow([
			'id' => $id,
			'user_id' => 'alice',
			'prompt' => 'say hi',
			'recurrence' => 'FREQ=DAILY',
			'starts_at' => self::STARTS_AT,
			'created_at' => self::STARTS_AT,
			'updated_at' => self::STARTS_AT,
			'last_run_at' => 0,
			'timezone' => 'UTC',
		]);
	}

	public function testListReturnsSessionId(): void {
		$this->assignmentMapper->method('findForUser')->with('alice')
			->willReturnCallback(static fn () => yield from [self::assignment(1), self::assignment(2), self::assignment(3)]);
		$this->sessionMapper->expects(self::once())->method('getSessionIdsForAssignments')
			->with('alice', [1, 2, 3])
			->willReturn([2 => 20, 1 => 10]);

		$response = $this->controller->getUserAssignments();

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$assignments = $response->getData()['assignments'];
		self::assertSame([10, 20, null], array_column($assignments, 'session_id'));
		self::assertSame('say hi', $assignments[0]['prompt']);
	}

	public function testGetReturnsSessionId(): void {
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn(self::assignment(1));
		$this->sessionMapper->method('getSessionIdsForAssignments')->with('alice', [1])
			->willReturn([1 => 10]);

		$response = $this->controller->getUserAssignment(1);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(10, $response->getData()['assignment']['session_id']);
	}

	public function testCreateReturnsSessionId(): void {
		$this->assignmentsService->method('createAssignment')
			->with('alice', 'Daily news', 'say hi', self::STARTS_AT, 'FREQ=DAILY', null, false)
			->willReturn(['assignment' => self::assignment(1), 'sessionId' => 10]);
		$this->sessionMapper->expects(self::never())->method('getSessionIdsForAssignments');

		$response = $this->controller->createUserAssignment('Daily news', 'say hi', self::STARTS_AT, 'FREQ=DAILY', null);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(10, $response->getData()['assignment']['session_id']);
	}

	public static function dataCreateError(): array {
		return [
			'invalid input' => [new BadRequestException('The title must not be empty'), Http::STATUS_BAD_REQUEST, ['error' => 'The title must not be empty']],
			'not logged in' => [new UnauthorizedException(), Http::STATUS_FORBIDDEN, ''],
			'internal error' => [new InternalException(), Http::STATUS_INTERNAL_SERVER_ERROR, ''],
		];
	}

	/**
	 * @dataProvider dataCreateError
	 */
	public function testCreateReturnsErrorStatus(\Exception $error, int $status, array|string $data): void {
		$this->assignmentsService->method('createAssignment')->willThrowException($error);

		$response = $this->controller->createUserAssignment('', 'say hi', self::STARTS_AT, 'FREQ=DAILY', null);

		self::assertSame($status, $response->getStatus());
		self::assertSame($data, $response->getData());
	}

	public function testUpdateReturnsSessionId(): void {
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn(self::assignment(1));
		$this->assignmentMapper->expects(self::once())->method('update')
			->with(self::callback(static fn (Assignment $assignment): bool => $assignment->getPrompt() === 'new prompt'))
			->willReturnArgument(0);
		$this->sessionMapper->method('getSessionIdsForAssignments')->with('alice', [1])
			->willReturn([1 => 10]);

		$response = $this->controller->updateUserAssignment(1, 'new prompt', null, null, null);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(10, $response->getData()['assignment']['session_id']);
		self::assertSame('new prompt', $response->getData()['assignment']['prompt']);
	}

	public function testUpdateDoesNotSaveWhenSessionLookupFails(): void {
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn(self::assignment(1));
		$this->sessionMapper->method('getSessionIdsForAssignments')->willThrowException(new Exception('db error'));
		$this->assignmentMapper->expects(self::never())->method('update');

		$response = $this->controller->updateUserAssignment(1, 'new prompt', null, null, null);

		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testCreatePassesNotify(): void {
		$assignment = self::assignment(1);
		$assignment->setNotify(true);
		$this->assignmentsService->expects(self::once())->method('createAssignment')
			->with('alice', 'Daily news', 'say hi', self::STARTS_AT, 'FREQ=DAILY', null, true)
			->willReturn(['assignment' => $assignment, 'sessionId' => 10]);

		$response = $this->controller->createUserAssignment('Daily news', 'say hi', self::STARTS_AT, 'FREQ=DAILY', null, true);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['assignment']['notify']);
	}

	public function testUpdateSetsNotify(): void {
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn(self::assignment(1));
		$this->assignmentMapper->expects(self::once())->method('update')
			->with(self::callback(static fn (Assignment $assignment): bool => $assignment->getNotify() === true))
			->willReturnArgument(0);
		$this->sessionMapper->method('getSessionIdsForAssignments')->willReturn([1 => 10]);

		$response = $this->controller->updateUserAssignment(1, null, null, null, null, true);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['assignment']['notify']);
	}

	public function testUpdateKeepsNotifyWhenOmitted(): void {
		$assignment = self::assignment(1);
		$assignment->setNotify(true);
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn($assignment);
		$this->assignmentMapper->expects(self::once())->method('update')
			->with(self::callback(static fn (Assignment $assignment): bool => $assignment->getNotify() === true))
			->willReturnArgument(0);
		$this->sessionMapper->method('getSessionIdsForAssignments')->willReturn([1 => 10]);

		$response = $this->controller->updateUserAssignment(1, 'new prompt', null, null, null);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['assignment']['notify']);
	}

	public function testNotifyFalseIsWrittenOnInsert(): void {
		$assignment = new Assignment();
		$assignment->setNotify(false);

		// the column defaults to true, so an unchanged false would be left out of the insert
		self::assertArrayHasKey('notify', $assignment->getUpdatedFields());
	}

	public function testPausedAssignmentIsNotDue(): void {
		$assignment = self::assignment(1);
		$now = (new \DateTimeImmutable())->setTimestamp(self::STARTS_AT + 86400 * 2);
		self::assertTrue($assignment->isDueToRun($now));

		$assignment->setPaused(true);

		self::assertFalse($assignment->isDueToRun($now));
	}

	public function testUpdatePauses(): void {
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn(self::assignment(1));
		$this->assignmentMapper->expects(self::once())->method('update')
			->with(self::callback(static fn (Assignment $assignment): bool => $assignment->getPaused() === true && $assignment->getLastRunAt() === 0))
			->willReturnArgument(0);
		$this->sessionMapper->method('getSessionIdsForAssignments')->willReturn([1 => 10]);

		$response = $this->controller->updateUserAssignment(1, null, null, null, null, null, true);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['assignment']['paused']);
	}

	public function testResumeSkipsMissedRuns(): void {
		$assignment = self::assignment(1);
		$assignment->setPaused(true);
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn($assignment);
		$this->assignmentMapper->expects(self::once())->method('update')
			->with(self::callback(static fn (Assignment $assignment): bool => $assignment->getPaused() === false && $assignment->getLastRunAt() === self::STARTS_AT))
			->willReturnArgument(0);
		$this->sessionMapper->method('getSessionIdsForAssignments')->willReturn([1 => 10]);

		$response = $this->controller->updateUserAssignment(1, null, null, null, null, null, false);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertFalse($response->getData()['assignment']['paused']);
	}

	public function testRunSchedulesRun(): void {
		$session = new Session();
		$session->setId(10);
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn(self::assignment(1));
		$this->sessionMapper->method('getUserSessionForAssignment')->with('alice', 1)->willReturn($session);
		$this->assignmentsService->expects(self::once())->method('scheduleAssignmentRun')->with('alice', 1);

		$response = $this->controller->runUserAssignment(1);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(10, $response->getData()['assignment']['session_id']);
	}

	public function testRunOfOtherUsersAssignmentIsNotFound(): void {
		$this->assignmentMapper->method('find')->with('alice', 1)->willThrowException(new DoesNotExistException(''));
		$this->assignmentsService->expects(self::never())->method('scheduleAssignmentRun');

		$response = $this->controller->runUserAssignment(1);

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testRunWithPendingApprovalConflicts(): void {
		$session = new Session();
		$session->setId(10);
		$session->setAgencyPendingActions('{}');
		$this->assignmentMapper->method('find')->with('alice', 1)->willReturn(self::assignment(1));
		$this->sessionMapper->method('getUserSessionForAssignment')->with('alice', 1)->willReturn($session);
		$this->assignmentsService->expects(self::never())->method('scheduleAssignmentRun');

		$response = $this->controller->runUserAssignment(1);

		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}
}
