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
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AssignmentsService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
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

	#[DataProvider('dataCreateError')]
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

	/**
	 * A time that has already passed today must not start a run right away
	 */
	#[DataProvider('scheduleChangeDataProvider')]
	public function testUpdateOfScheduleSkipsPassedOccurrences(?string $prompt, ?string $recurrence, string $lastRunAt, string $firstRunAt): void {
		$assignment = Assignment::fromRow([
			'id' => 1,
			'user_id' => 'alice',
			'prompt' => 'say hi',
			'recurrence' => 'FREQ=DAILY;BYHOUR=18;BYMINUTE=0;BYSECOND=0',
			'starts_at' => self::STARTS_AT - 10 * 86400,
			'created_at' => self::STARTS_AT,
			'updated_at' => self::STARTS_AT,
			'last_run_at' => (new \DateTimeImmutable($lastRunAt))->getTimestamp(),
			'timezone' => 'UTC',
		]);
		$this->assignmentMapper->method('find')->willReturn($assignment);
		$this->assignmentMapper->expects(self::once())->method('update')->with($assignment);

		$response = $this->controller->updateUserAssignment(1, $prompt, $recurrence, null, null);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$firstRun = new \DateTimeImmutable($firstRunAt);
		self::assertFalse($assignment->isDueToRun($firstRun->modify('-1 second')));
		self::assertTrue($assignment->isDueToRun($firstRun));
	}

	/**
	 * The background job may not have started a due run yet when the schedule is changed
	 */
	#[DataProvider('dueRunDataProvider')]
	public function testUpdateOfScheduleKeepsDueRun(string $oldRecurrence, string $recurrence, string $lastRunAt, bool $isDue): void {
		$lastRun = (new \DateTimeImmutable($lastRunAt))->getTimestamp();
		$assignment = Assignment::fromRow([
			'id' => 1,
			'user_id' => 'alice',
			'prompt' => 'say hi',
			'recurrence' => $oldRecurrence,
			'starts_at' => self::STARTS_AT - 10 * 86400,
			'created_at' => self::STARTS_AT,
			'updated_at' => self::STARTS_AT,
			'last_run_at' => $lastRun,
			'timezone' => 'UTC',
		]);
		$this->assignmentMapper->method('find')->willReturn($assignment);

		$this->controller->updateUserAssignment(1, null, $recurrence, null, null);

		self::assertSame($isDue, $assignment->isDueToRun(new \DateTimeImmutable('@' . self::STARTS_AT)));
		self::assertSame($isDue ? $lastRun : self::STARTS_AT, $assignment->getLastRunAt());
	}

	public static function dueRunDataProvider(): array {
		// it is Thursday, 2026-01-01T00:00:00Z
		$daily = 'FREQ=DAILY;BYHOUR=18;BYMINUTE=0;BYSECOND=0';
		$weekdays = 'FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR;BYHOUR=18;BYMINUTE=0;BYSECOND=0';
		return [
			'due in both' => [$daily, $weekdays, '2025-12-30T18:00:00Z', true],
			'not due before' => [$daily, $weekdays, '2025-12-31T18:00:00Z', false],
			'due at another time' => [$daily, 'FREQ=DAILY;BYHOUR=17;BYMINUTE=0;BYSECOND=0', '2025-12-30T18:00:00Z', false],
			'not on that day' => [$daily, 'FREQ=WEEKLY;BYDAY=MO;BYHOUR=18;BYMINUTE=0;BYSECOND=0', '2025-12-30T18:00:00Z', false],
			'first due run is not in the new one, a later one is' => [$daily, $weekdays, '2025-12-26T18:00:00Z', true],
			'new one also has an earlier time' => [$daily, 'FREQ=DAILY;BYHOUR=17,18;BYMINUTE=0;BYSECOND=0', '2025-12-30T18:00:00Z', true],
			'only a later due run is in both' => [$daily, 'FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR;BYHOUR=17,18;BYMINUTE=0;BYSECOND=0', '2025-12-26T18:00:00Z', true],
			// must not go through all runs since the start
			'every second' => ['FREQ=SECONDLY;BYDAY=MO,TU,WE,TH,FR,SA,SU;BYSETPOS=1', 'FREQ=SECONDLY;INTERVAL=1;BYDAY=MO,TU,WE,TH,FR,SA,SU;BYSETPOS=1', '2025-12-31T23:59:55Z', true],
		];
	}

	/**
	 * Changing the recurrence sets the last run, which must not keep a one-time assignment from running
	 */
	public function testUpdateToOneTimeStillRuns(): void {
		$startsAt = self::STARTS_AT + 5 * 86400;
		$assignment = Assignment::fromRow([
			'id' => 1,
			'user_id' => 'alice',
			'prompt' => 'say hi',
			'recurrence' => 'FREQ=DAILY',
			'starts_at' => $startsAt,
			'created_at' => self::STARTS_AT,
			'updated_at' => self::STARTS_AT,
			'last_run_at' => 0,
			'timezone' => 'UTC',
		]);
		$this->assignmentMapper->method('find')->willReturn($assignment);

		$this->controller->updateUserAssignment(1, null, 'FREQ=WEEKLY', null, null);
		$this->controller->updateUserAssignment(1, null, '', null, null);

		self::assertFalse($assignment->isDueToRun(new \DateTimeImmutable('@' . ($startsAt - 1))));
		self::assertTrue($assignment->isDueToRun(new \DateTimeImmutable('@' . $startsAt)));
	}

	public static function scheduleChangeDataProvider(): array {
		// it is 2026-01-01T00:00:00Z
		return [
			'time that has passed since the last run' => [null, 'FREQ=DAILY;BYHOUR=20;BYMINUTE=0;BYSECOND=0', '2025-12-31T18:00:00Z', '2026-01-01T20:00:00Z'],
			'has never run' => [null, 'FREQ=DAILY;BYHOUR=20;BYMINUTE=0;BYSECOND=0', '@0', '2026-01-01T20:00:00Z'],
			'time that is still to come' => [null, 'FREQ=DAILY;BYHOUR=7;BYMINUTE=0;BYSECOND=0', '2025-12-31T18:00:00Z', '2026-01-01T07:00:00Z'],
			'only the prompt' => ['new prompt', null, '2025-12-30T18:00:00Z', '2025-12-31T18:00:00Z'],
			'same schedule' => [null, 'FREQ=DAILY;BYHOUR=18;BYMINUTE=0;BYSECOND=0', '2025-12-30T18:00:00Z', '2025-12-31T18:00:00Z'],
		];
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
}
