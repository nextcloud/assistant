<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\TaskRuntimeEstimator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use OCP\TaskProcessing\Exception\Exception;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * Runs against the task table of a real database, with a task type of its own that no provider has
 *
 * @group DB
 */
class TaskRuntimeEstimatorTest extends TestCase {
	private const TASK_TYPE = 'assistant_test:estimate';
	private const APP_ID = 'assistant_test:research';
	private const NOW = 2_000_000_000;

	private IDBConnection $db;
	private IManager&MockObject $taskProcessingManager;
	private TaskRuntimeEstimator $estimator;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->taskProcessingManager = $this->createMock(IManager::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));
		$this->estimator = new TaskRuntimeEstimator($this->db, $this->taskProcessingManager, $timeFactory);
	}

	protected function tearDown(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('taskprocessing_tasks')
			->where($qb->expr()->eq('type', $qb->createNamedParameter(self::TASK_TYPE)))
			->executeStatement();
		parent::tearDown();
	}

	/**
	 * @param int $waited seconds from being scheduled to being started
	 * @param int $ran seconds from being started to the result
	 */
	private function addTask(int $waited, int $ran, string $appId = 'assistant', int $status = Task::STATUS_SUCCESSFUL, int $endedDaysAgo = 1): void {
		$endedAt = self::NOW - $endedDaysAgo * 24 * 60 * 60;
		$qb = $this->db->getQueryBuilder();
		$qb->insert('taskprocessing_tasks')
			->values([
				'type' => $qb->createNamedParameter(self::TASK_TYPE),
				'input' => $qb->createNamedParameter('{}'),
				'status' => $qb->createNamedParameter($status, IQueryBuilder::PARAM_INT),
				'app_id' => $qb->createNamedParameter($appId),
				'scheduled_at' => $qb->createNamedParameter($endedAt - $ran - $waited, IQueryBuilder::PARAM_INT),
				'started_at' => $qb->createNamedParameter($endedAt - $ran, IQueryBuilder::PARAM_INT),
				'ended_at' => $qb->createNamedParameter($endedAt, IQueryBuilder::PARAM_INT),
				'last_updated' => $qb->createNamedParameter($endedAt, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function expectProvider(int $expectedRuntime): void {
		$provider = $this->createMock(IProvider::class);
		$provider->method('getExpectedRuntime')->willReturn($expectedRuntime);
		$this->taskProcessingManager->method('getPreferredProvider')->with(self::TASK_TYPE)->willReturn($provider);
	}

	public function testAveragesTheWaitAndRuntimeOfRecentSuccessfulTasks(): void {
		$this->addTask(10, 30);
		$this->addTask(0, 50);
		$this->addTask(5, 25);
		// not counted
		$this->addTask(0, 500, status: Task::STATUS_FAILED);
		$this->addTask(0, 500, endedDaysAgo: TaskRuntimeEstimator::HISTORY_DAYS + 1);
		$this->taskProcessingManager->expects($this->never())->method('getPreferredProvider');

		$this->assertSame(40, $this->estimator->estimate(self::TASK_TYPE));
	}

	public function testPrefersTheTasksOfTheApp(): void {
		$this->addTask(0, 100, self::APP_ID);
		$this->addTask(0, 120, self::APP_ID);
		$this->addTask(0, 140, self::APP_ID);
		$this->addTask(0, 10);

		$this->assertSame(120, $this->estimator->estimate(self::TASK_TYPE, self::APP_ID));
	}

	public function testUsesAllAppsWhenTheAppHasTooFewTasks(): void {
		$this->addTask(0, 100, self::APP_ID);
		$this->addTask(0, 20);
		$this->addTask(0, 30);

		$this->assertSame(50, $this->estimator->estimate(self::TASK_TYPE, self::APP_ID));
	}

	public function testUsesTheExpectedRuntimeOfTheProviderWithoutEnoughHistory(): void {
		$this->addTask(0, 100);
		$this->addTask(0, 100);
		$this->expectProvider(45);

		$this->assertSame(45, $this->estimator->estimate(self::TASK_TYPE));
	}

	public function testIsUnknownWithoutHistoryAndExpectedRuntime(): void {
		$this->expectProvider(0);

		$this->assertNull($this->estimator->estimate(self::TASK_TYPE));
	}

	public function testIsUnknownWithoutProvider(): void {
		$this->taskProcessingManager->method('getPreferredProvider')->willThrowException(new Exception('No matching provider found'));

		$this->assertNull($this->estimator->estimate(self::TASK_TYPE));
	}
}
